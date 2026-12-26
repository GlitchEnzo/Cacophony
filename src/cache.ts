/**
 * Stores songs on the device, within a size cap, dropping the least recently played first.
 * The interface calls pinned songs "Saved" and the rest "Cached".
 */
import type { CacheEntry, Db } from './db';
import type { DownloadFailure, DownloadRequest, DownloadResult } from './download';
import type { Song } from './library';

export type SaveResult = 'saved' | 'full' | Exclude<DownloadFailure, 'too-big' | 'quota'>;
export const DEFAULT_CAP = 2e9;

/**
 * Picks which songs to remove so the rest fit under the cap, oldest play first.
 * Returns null when they can't fit without touching pinned or protected songs.
 */
export function planEviction(entries: CacheEntry[], cap: number, protectedIds: Set<string>): string[] | null {
  let total = entries.reduce((sum, e) => sum + e.size, 0);
  const removable = entries.filter(e => !e.pinned && !protectedIds.has(e.id))
    .sort((a, b) => a.lastPlayed - b.lastPlayed);
  const remove: string[] = [];
  for (const entry of removable) {
    if (total <= cap) break;
    remove.push(entry.id);
    total -= entry.size;
  }
  return total <= cap ? remove : null;
}

interface Job { song: Song; keep: boolean; finish: (result: SaveResult) => void; promise: Promise<SaveResult> }

export class SongCache {
  cap = DEFAULT_CAP;
  /** The song being played is never removed. */
  playingId = '';
  /** Called whenever what's saved, or being saved, changes. */
  onChange: () => void = () => {};

  private readonly entries = new Map<string, CacheEntry>();
  private readonly pending: Job[] = [];
  private active: Job | null = null;
  private activeNumber = 0;
  private readonly results = new Map<number, (r: DownloadResult) => void>();

  private constructor(
    private readonly db: Db,
    private readonly folder: FileSystemDirectoryHandle,
    private readonly worker: Worker,
  ) {
    worker.onmessage = (e: MessageEvent<DownloadResult>) => {
      this.results.get(e.data.job)?.(e.data);
      this.results.delete(e.data.job);
    };
  }

  static async open(db: Db): Promise<SongCache> {
    const root = await navigator.storage.getDirectory();
    const folder = await root.getDirectoryHandle('songs', { create: true });
    const worker = new Worker(new URL('./download.worker.ts', import.meta.url), { type: 'module' });
    const cache = new SongCache(db, folder, worker);
    cache.cap = await db.setting('cap', DEFAULT_CAP);
    for (const entry of await db.all('cache')) cache.entries.set(entry.id, entry);
    await cache.removeLeftovers();
    return cache;
  }

  has(id: string): boolean { return this.entries.has(id); }
  isPinned(id: string): boolean { return this.entries.get(id)?.pinned ?? false; }
  isDownloading(id: string): boolean { return this.active?.song.id === id; }
  isWaiting(id: string): boolean { return this.pending.some(j => j.song.id === id); }
  /** Songs the user asked to save that aren't stored yet, in the order they'll download. */
  get queue(): Song[] {
    return [...this.active ? [this.active] : [], ...this.pending].filter(j => j.keep && !this.has(j.song.id)).map(j => j.song);
  }
  get used(): number { return this.total(() => true); }
  get pinnedSize(): number { return this.total(e => e.pinned); }
  get count(): number { return this.entries.size; }
  get pinnedCount(): number { return [...this.entries.values()].filter(e => e.pinned).length; }

  /** The saved copy, or null if there isn't one. Marks it as just played. */
  async read(id: string): Promise<Blob | null> {
    const entry = this.entries.get(id);
    if (!entry) return null;
    try {
      const file = await (await this.folder.getFileHandle(entry.file)).getFile();
      if (file.size !== entry.size) throw new Error('Saved copy is incomplete');
      entry.lastPlayed = Date.now();
      await this.db.put('cache', entry);
      return file.slice(0, file.size, entry.type);
    } catch {
      // Another tab, or the browser, removed it.
      await this.remove(id);
      return null;
    }
  }

  /** Saves songs in the background as they're played, replacing earlier requests that haven't started. */
  saveSoon(songs: Song[]): void {
    for (const job of this.pending.filter(j => !j.keep)) this.drop(job, 'aborted');
    for (const song of songs) if (!song.streamOnly && !this.has(song.id)) void this.enqueue(song, false);
    this.onChange();
  }

  /** Saves a song and keeps it until the user says otherwise. */
  async keep(song: Song): Promise<SaveResult> {
    if (!this.has(song.id)) return this.enqueue(song, true);
    await this.setPinned(song.id, true);
    return 'saved';
  }

  /** A stored copy stays until space is needed. A download that hasn't finished is cancelled. */
  async release(id: string): Promise<void> {
    const playing = id === this.playingId; // and so cached anyway
    for (const job of this.pending.filter(j => j.song.id === id)) {
      job.keep = false;
      if (!playing) this.drop(job, 'aborted');
    }
    if (this.active?.song.id === id) {
      this.active.keep = false;
      if (!playing) this.abortActive();
    }
    await this.setPinned(id, false);
  }

  async remove(id: string): Promise<void> {
    for (const job of this.pending.filter(j => j.song.id === id)) this.drop(job, 'aborted');
    if (this.active?.song.id === id) this.abortActive();
    const entry = this.entries.get(id);
    if (entry) {
      this.entries.delete(id);
      await this.db.delete('cache', id);
      await this.folder.removeEntry(entry.file).catch(() => {});
    }
    this.onChange();
  }

  async clear(): Promise<void> {
    const ids = new Set([...this.entries.keys(), ...this.pending.map(j => j.song.id)]);
    if (this.active) ids.add(this.active.song.id);
    for (const id of ids) await this.remove(id);
  }

  /** Changes the cap. Returns false, changing nothing, if kept songs alone would exceed it. */
  async setCap(cap: number): Promise<boolean> {
    if (this.pinnedSize > cap) return false;
    this.cap = cap;
    await this.db.put('settings', { id: 'cap', value: cap });
    for (const id of planEviction([...this.entries.values()], cap, new Set([this.playingId])) ?? []) await this.remove(id);
    this.onChange();
    return true;
  }

  /** After a fresh library load: forgets songs that are gone and refetches kept ones that were replaced. */
  async reconcile(songs: Map<string, Song>): Promise<void> {
    if (!songs.size) return;
    for (const entry of [...this.entries.values()]) {
      const song = songs.get(entry.id);
      if (song && (!song.size || song.size === entry.size)) continue;
      await this.remove(entry.id);
      if (song && entry.pinned) void this.keep(song);
    }
  }

  private total(match: (e: CacheEntry) => boolean): number {
    let sum = 0;
    for (const e of this.entries.values()) if (match(e)) sum += e.size;
    return sum;
  }

  private async setPinned(id: string, pinned: boolean): Promise<void> {
    const entry = this.entries.get(id);
    if (entry && entry.pinned !== pinned) {
      entry.pinned = pinned;
      await this.db.put('cache', entry);
    }
    this.onChange();
  }

  private enqueue(song: Song, keep: boolean): Promise<SaveResult> {
    const existing = this.active?.song.id === song.id ? this.active : this.pending.find(j => j.song.id === song.id);
    if (existing) { existing.keep ||= keep; this.onChange(); return existing.promise; }
    let finish!: (r: SaveResult) => void;
    const promise = new Promise<SaveResult>(resolve => { finish = resolve; });
    const job: Job = { song, keep, finish, promise };
    // What's playing matters sooner than a long list of songs to save.
    if (keep) this.pending.push(job);
    else this.pending.splice(this.pending.findIndex(j => j.keep) >>> 0, 0, job);
    if (this.active) this.onChange(); else void this.run();
    return promise;
  }

  private abortActive(): void {
    this.worker.postMessage({ abort: this.activeNumber } satisfies DownloadRequest);
  }

  private drop(job: Job, result: SaveResult): void {
    const at = this.pending.indexOf(job);
    if (at >= 0) this.pending.splice(at, 1);
    job.finish(result);
  }

  private async run(): Promise<void> {
    if (this.active) return;
    while (this.active = this.pending.shift() ?? null) {
      this.onChange();
      const job: Job = this.active;
      let result: SaveResult;
      try {
        result = await this.save(job);
        // The user may have changed their mind while the copy was being recorded.
        if (result === 'saved') await this.setPinned(job.song.id, job.keep);
      } catch { result = 'network'; }
      job.finish(result);
    }
    this.onChange();
  }

  private async save(job: Job): Promise<SaveResult> {
    const { song } = job;
    for (;;) {
      const room = this.cap - this.pinnedSize;
      if ((song.size ?? 1) > room) return 'full';
      const file = crypto.randomUUID();
      const result = await this.download(song.url, file, room);
      if (result.ok) {
        const entry: CacheEntry = {
          id: song.id, file, size: result.size, type: result.type, lastPlayed: Date.now(), pinned: job.keep,
        };
        const others = [...this.entries.values()];
        const remove = planEviction([...others, entry], this.cap, new Set([entry.id, this.playingId]));
        if (!remove) {
          await this.folder.removeEntry(file).catch(() => {});
          return 'full';
        }
        for (const id of remove) await this.remove(id);
        await this.db.put('cache', entry);
        this.entries.set(entry.id, entry);
        return 'saved';
      }
      if (result.reason === 'too-big') return 'full';
      if (result.reason !== 'quota') return result.reason;
      // The browser ran out of space below our own cap: free the oldest song and try again.
      const oldest = [...this.entries.values()]
        .filter(e => !e.pinned && e.id !== this.playingId)
        .sort((a, b) => a.lastPlayed - b.lastPlayed)[0];
      if (!oldest) return 'full';
      await this.remove(oldest.id);
    }
  }

  private download(url: string, file: string, maxBytes: number): Promise<DownloadResult> {
    const job = ++this.activeNumber;
    return new Promise(resolve => {
      this.results.set(job, resolve);
      this.worker.postMessage({ job, url, file, maxBytes } satisfies DownloadRequest);
    });
  }

  /** Deletes files from downloads that were cut off by closing the page. */
  private async removeLeftovers(): Promise<void> {
    const known = new Set([...this.entries.values()].map(e => e.file));
    const names: string[] = [];
    for await (const name of (this.folder as unknown as { keys(): AsyncIterable<string> }).keys()) names.push(name);
    // Files another tab is still writing are locked, so removing them fails harmlessly.
    for (const name of names) if (!known.has(name)) await this.folder.removeEntry(name).catch(() => {});
  }
}
