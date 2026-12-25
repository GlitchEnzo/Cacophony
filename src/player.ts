/** Plays a queue of songs, from the device when possible and the network otherwise. */
import type { SongCache } from './cache';
import type { Song } from './library';

export class Player {
  readonly audio = new Audio();
  queue: Song[] = [];
  index = -1;
  fromDevice = false;
  onChange: () => void = () => {};
  onProblem: (message: string) => void = () => {};

  private objectUrl = '';
  /** Goes up on every load, so a slow load can tell it has been overtaken. */
  private turn = 0;
  private failures = 0;

  constructor(private readonly cache: SongCache | null) {
    const { audio } = this;
    audio.preload = 'auto';
    for (const name of ['play', 'pause', 'timeupdate', 'durationchange', 'volumechange']) {
      audio.addEventListener(name, () => this.onChange());
    }
    audio.addEventListener('playing', () => { this.failures = 0; });
    audio.addEventListener('ended', () => void this.next());
    audio.addEventListener('error', () => void this.recover());
    for (const name of ['loadedmetadata', 'seeked', 'ratechange']) {
      audio.addEventListener(name, () => this.reportPosition());
    }
    this.connectMediaKeys();
  }

  get current(): Song | undefined { return this.queue[this.index]; }

  start(songs: Song[], index: number): Promise<void> {
    this.queue = [...songs];
    this.failures = 0;
    return this.load(index);
  }

  toggle(): void {
    if (!this.current) return;
    if (this.audio.paused) this.play(); else this.audio.pause();
  }

  next(): Promise<void> { return this.step(1); }

  /** Restarts the song first, like most players, unless it has only just begun. */
  previous(): Promise<void> {
    if (this.audio.currentTime > 3 || this.index <= 0) {
      this.seek(0);
      return Promise.resolve();
    }
    return this.step(-1);
  }

  seek(seconds: number): void {
    if (Number.isFinite(this.audio.duration)) {
      this.audio.currentTime = Math.min(Math.max(0, seconds), this.audio.duration);
    }
  }

  stop(): void {
    this.turn++;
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

  private async step(direction: 1 | -1): Promise<void> {
    let index = this.index + direction;
    if (!navigator.onLine && this.cache) {
      while (this.queue[index] && !this.cache.has(this.queue[index]!.id)) index += direction;
    }
    if (this.queue[index]) await this.load(index);
    else this.onChange();
  }

  private async load(index: number): Promise<void> {
    const song = this.queue[index];
    if (!song) return;
    const turn = ++this.turn;
    this.index = index;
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
      this.onProblem(`You're offline and “${song.title}” isn't saved on this device.`);
      this.onChange();
      return;
    }
    this.audio.src = saved ? this.objectUrl = URL.createObjectURL(saved) : song.url;
    this.describe(song);
    this.play();
    this.onChange();

    const next = this.queue[index + 1];
    this.cache?.saveSoon(next ? [song, next] : [song]);
  }

  private play(): void {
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
    if (this.fromDevice && navigator.onLine) {
      // The saved copy may be damaged, so fall back to the original.
      const turn = this.turn;
      await this.cache?.remove(song.id);
      if (turn === this.turn) await this.load(this.index);
      return;
    }
    this.onProblem(`Couldn't play “${song.title}”.`);
    if (++this.failures < Math.min(this.queue.length, 5)) await this.next();
  }

  private releaseUrl(): void {
    if (this.objectUrl) URL.revokeObjectURL(this.objectUrl);
    this.objectUrl = '';
  }

  private describe(song: Song): void {
    if (!('mediaSession' in navigator)) return;
    navigator.mediaSession.metadata = new MediaMetadata({
      title: song.title, artist: song.artist, album: song.album,
      artwork: [{ src: new URL('icon-512.png', document.baseURI).href, sizes: '512x512', type: 'image/png' }],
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
    on('play', () => { if (this.current) this.play(); });
    on('pause', () => this.audio.pause());
    on('nexttrack', () => void this.next());
    on('previoustrack', () => void this.previous());
    on('seekto', d => { if (d.seekTime !== undefined) this.seek(d.seekTime); });
  }
}
