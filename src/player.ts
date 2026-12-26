/** Plays a queue of songs, from the device when possible and the network otherwise. */
import type { SongCache } from './cache';
import type { Song } from './library';

/** What happens when a song ends: carry on to the end of the queue, go round it, or replay the song. */
export type Repeat = 'off' | 'all' | 'one';

export class Player {
  readonly audio = new Audio();
  queue: Song[] = [];
  index = -1;
  fromDevice = false;
  repeat: Repeat = 'off';
  onChange: () => void = () => {};
  onProblem: (message: string) => void = () => {};

  private objectUrl = '';
  /** Goes up on every load, so a slow load can tell it has been overtaken. */
  private turn = 0;
  private failures = 0;
  /** True once the audio element holds the current song, not the one before it. */
  private loaded = false;
  /** Where to start once the song's length is known. */
  private startAt = 0;
  /** Chosen while paused, by skipping or from the last visit, and not played yet. */
  private cued = false;

  constructor(private readonly cache: SongCache | null) {
    const { audio } = this;
    audio.preload = 'auto';
    for (const name of ['play', 'pause', 'timeupdate', 'durationchange', 'volumechange']) {
      audio.addEventListener(name, () => this.onChange());
    }
    audio.addEventListener('playing', () => { this.failures = 0; });
    audio.addEventListener('ended', () => {
      if (this.repeat === 'one') { this.seek(0); this.play(); } else void this.step(1, true);
    });
    audio.addEventListener('error', () => void this.recover());
    audio.addEventListener('loadedmetadata', () => {
      if (this.startAt) audio.currentTime = this.startAt;
      this.startAt = 0;
    });
    for (const name of ['loadedmetadata', 'seeked', 'ratechange']) {
      audio.addEventListener(name, () => this.reportPosition());
    }
    this.connectMediaKeys();
  }

  get current(): Song | undefined { return this.queue[this.index]; }

  /** Seconds into the current song. */
  get position(): number {
    if (!this.loaded || this.startAt) return this.startAt;
    return this.audio.ended ? 0 : this.audio.currentTime;
  }

  start(songs: Song[], index: number): Promise<void> {
    this.queue = [...songs];
    this.failures = 0;
    return this.load(index);
  }

  /** Shows a queue from the last visit, paused. Nothing is stored on the device until it plays. */
  restore(songs: Song[], index: number, seconds: number): Promise<void> {
    this.queue = [...songs];
    return this.load(index, seconds, false);
  }

  toggle(): void {
    if (this.audio.paused) this.resume(); else this.audio.pause();
  }

  private resume(): void {
    if (!this.current) return;
    if (this.loaded) this.play();
    else void this.load(this.index, this.startAt);
  }

  /** Paused by the user, rather than for a moment while the next song loads. */
  private get idle(): boolean { return this.cued || (this.loaded && this.audio.paused); }

  /** Skipping while paused stays paused. */
  next(): Promise<void> { return this.step(1, !this.idle); }

  /** Restarts the song first, like most players, unless it has only just begun. */
  previous(): Promise<void> {
    if (this.audio.ended || this.position > 3 || (this.index <= 0 && this.repeat !== 'all')) {
      this.seek(0);
      return Promise.resolve();
    }
    return this.step(-1, !this.idle);
  }

  /** Swaps in fresh details, such as new art, after the library is reloaded. */
  updateSongs(library: Map<string, Song>): void {
    if (!this.current) return;
    this.queue = this.queue.map(song => library.get(song.id) ?? song);
    this.describe(this.current);
    this.onChange();
  }

  seek(seconds: number): void {
    if (this.loaded && Number.isFinite(this.audio.duration)) {
      this.audio.currentTime = Math.min(Math.max(0, seconds), this.audio.duration);
    } else this.startAt = Math.max(0, seconds);
  }

  stop(): void {
    this.turn++;
    this.loaded = this.cued = false;
    this.startAt = 0;
    this.audio.pause();
    this.audio.removeAttribute('src');
    this.audio.load();
    this.releaseUrl();
    this.queue = [];
    this.index = -1;
    if (this.cache) this.cache.playingId = '';
    if ('mediaSession' in navigator) navigator.mediaSession.metadata = null;
    this.onChange();
  }

  private async step(direction: 1 | -1, play: boolean): Promise<void> {
    const { length } = this.queue;
    let { index } = this;
    for (let tries = 0; tries < length; tries++) {
      index += direction;
      if (this.repeat === 'all') index = (index + length) % length;
      const song = this.queue[index];
      if (!song) break;
      // Offline, pass over songs that aren't on the device.
      if (navigator.onLine || !this.cache || this.cache.has(song.id)) return this.load(index, 0, play);
    }
    this.onChange();
  }

  private async load(index: number, startAt = 0, play = true): Promise<void> {
    const song = this.queue[index];
    if (!song) return;
    const turn = ++this.turn;
    this.index = index;
    this.loaded = false;
    this.startAt = startAt;
    this.cued = !play;
    this.audio.pause();
    if (this.cache) this.cache.playingId = song.id;
    this.onChange();

    const saved = await this.cache?.read(song.id) ?? null;
    if (turn !== this.turn) return;
    this.releaseUrl();
    this.fromDevice = saved !== null;
    if (!saved && !navigator.onLine) {
      this.audio.removeAttribute('src');
      this.audio.load();
      if (play) this.onProblem(`You're offline and “${song.title}” isn't stored on this device.`);
      this.onChange();
      return;
    }
    this.audio.preload = play ? 'auto' : 'metadata';
    this.audio.src = saved ? this.objectUrl = URL.createObjectURL(saved) : song.url;
    this.loaded = true;
    this.describe(song);
    if (play) {
      this.play();
      this.saveAhead();
    }
    this.onChange();
  }

  private saveAhead(): void {
    const songs = this.queue.slice(this.index, this.index + 2);
    if (songs.length === 1 && this.repeat === 'all') songs.push(this.queue[0]!);
    this.cache?.saveSoon(songs);
  }

  private play(): void {
    if (this.cued) {
      this.cued = false;
      this.audio.preload = 'auto';
      this.saveAhead();
    }
    this.audio.play().catch((error: unknown) => {
      // NotAllowedError: the browser wants a tap first. Other failures arrive as "error" events.
      if (error instanceof DOMException && error.name === 'NotAllowedError') {
        this.onProblem('Your browser blocked playback. Press play to start.');
      }
    });
  }

  private async recover(): Promise<void> {
    const song = this.current;
    if (!song || !this.audio.hasAttribute('src')) return;
    if (this.cued) {
      // Nobody asked for sound yet, so stay quiet. Pressing play tries again.
      const { position } = this;
      this.audio.removeAttribute('src');
      this.audio.load();
      this.loaded = false;
      this.startAt = position;
      return;
    }
    if (this.fromDevice && navigator.onLine) {
      // The saved copy may be damaged, so fall back to the original.
      const turn = this.turn;
      await this.cache?.remove(song.id);
      if (turn === this.turn) await this.load(this.index);
      return;
    }
    this.onProblem(`Couldn't play “${song.title}”.`);
    if (++this.failures < Math.min(this.queue.length, 5)) await this.step(1, true);
  }

  private releaseUrl(): void {
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl);
    this.objectUrl = '';
  }

  private describe(song: Song): void {
    if (!('mediaSession' in navigator)) return;
    navigator.mediaSession.metadata = new MediaMetadata({
      title: song.title, artist: song.artist, album: song.album,
      artwork: song.art ? [{ src: song.art }]
        : [{ src: new URL('icon-512.png', document.baseURI).href, sizes: '512x512', type: 'image/png' }],
    });
  }

  private reportPosition(): void {
    const { duration, currentTime, playbackRate } = this.audio;
    if (!('mediaSession' in navigator) || !Number.isFinite(duration) || duration <= 0) return;
    navigator.mediaSession.setPositionState?.({ duration, playbackRate, position: Math.min(currentTime, duration) });
  }

  private connectMediaKeys(): void {
    if (!('mediaSession' in navigator)) return;
    const on = (action: MediaSessionAction, handler: MediaSessionActionHandler) => {
      try { navigator.mediaSession.setActionHandler(action, handler); } catch { /* not supported here */ }
    };
    on('play', () => this.resume());
    on('pause', () => this.audio.pause());
    on('nexttrack', () => void this.next());
    on('previoustrack', () => void this.previous());
    on('seekto', d => { if (d.seekTime !== undefined) this.seek(d.seekTime); });
  }
}
