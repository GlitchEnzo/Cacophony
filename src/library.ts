/** Pure library logic: parsing, merging, grouping and searching. No DOM or storage. */

export interface Song {
  /** The absolute URL, which doubles as the unique id. */
  id: string;
  url: string;
  title: string;
  artist: string;
  albumArtist: string;
  album: string;
  genre: string;
  disc: number;
  track: number;
  /** Length in seconds, when known. */
  seconds?: number;
  /** Address of the album's picture. */
  art?: string;
  /** Bytes, when known. A change means the file on the server was replaced. */
  size?: number;
  /** The server doesn't send CORS headers, so the song can play but can't be saved. */
  streamOnly?: boolean;
  /** Added by hand in this browser, rather than listed in library.json. */
  added?: boolean;
}

export interface Album { key: string; name: string; artist: string; songs: Song[]; art?: string; seconds?: number }
export interface Artist { name: string; albums: Album[] }
export interface Genre { name: string; artists: Artist[] }

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

const text = (value: unknown, fallback: string): string =>
  typeof value === 'string' && value.trim() ? value.trim() : fallback;

const count = (value: unknown): number => {
  const n = typeof value === 'number' ? value : parseInt(String(value ?? ''), 10);
  return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0;
};

const UNKNOWN_ALBUM = 'Unknown album';

function webAddress(address: string, baseUrl: string): URL | null {
  let url: URL;
  try { url = new URL(address, baseUrl); } catch { return null; }
  return url.protocol === 'https:' || url.protocol === 'http:' ? url : null;
}

/** Reads one untrusted record. Returns null when it has no usable http(s) address. */
export function parseSong(raw: unknown, baseUrl: string): Song | null {
  if (typeof raw !== 'object' || raw === null) return null;
  const r = raw as Record<string, unknown>;
  const address = text(r.url, '');
  if (!address) return null;
  const url = webAddress(address, baseUrl);
  if (!url) return null;
  url.hash = '';

  const artist = text(r.artist, 'Unknown artist');
  const song: Song = {
    id: url.href, url: url.href,
    title: text(r.title, guessDetails(url.href).title),
    artist,
    albumArtist: text(r.albumArtist, artist),
    album: text(r.album, UNKNOWN_ALBUM),
    genre: text(r.genre, 'Unknown genre'),
    disc: count(r.disc),
    track: count(r.track),
  };
  const art = text(r.art, '') && webAddress(text(r.art, ''), baseUrl);
  if (art) song.art = art.href;
  if (count(r.seconds)) song.seconds = count(r.seconds);
  if (count(r.size)) song.size = count(r.size);
  if (r.streamOnly === true) song.streamOnly = true;
  return song;
}

/** Reads a library file: `{ "songs": [...] }`. Throws when it isn't one. */
export function parseLibrary(data: unknown, baseUrl: string): Song[] {
  const songs = (data as { songs?: unknown } | null)?.songs;
  if (!Array.isArray(songs)) throw new Error('This file has no list of songs.');
  return songs.map(s => parseSong(s, baseUrl)).filter(s => s !== null);
}

/** Best guess at song details from ".../Artist/Album/01 - Title.mp3" or "Artist - Title.mp3". */
export function guessDetails(address: string): { title: string; artist: string; track: number } {
  const last = new URL(address).pathname.split('/').pop() ?? '';
  let name = last;
  try { name = decodeURIComponent(last); } catch { /* keep the raw name */ }
  name = name.replace(/\.[a-z0-9]{2,4}$/i, '').replace(/_/g, ' ').replace(/\s+/g, ' ').trim();

  let track = 0;
  const numbered = /^(\d{1,3})(?:\s*[-.]\s*|\s+)(\S.*)$/.exec(name);
  if (numbered) { track = parseInt(numbered[1]!, 10); name = numbered[2]!; }

  const dash = name.indexOf(' - ');
  const artist = dash > 0 ? name.slice(0, dash).trim() : '';
  const title = (dash > 0 ? name.slice(dash + 3) : name).trim();
  return { title: title || 'Untitled', artist, track };
}

const fold = (s: string): string => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

export class Library {
  readonly songs: Song[];
  readonly byId = new Map<string, Song>();
  readonly genres: Genre[];
  readonly artists: Artist[];
  readonly albums: Album[];

  /** Earlier lists win when the same address appears twice. */
  constructor(...sources: Song[][]) {
    for (const song of sources.flat()) if (!this.byId.has(song.id)) this.byId.set(song.id, song);
    this.songs = [...this.byId.values()].sort((a, b) =>
      collator.compare(a.albumArtist, b.albumArtist) || collator.compare(a.album, b.album) ||
      a.disc - b.disc || a.track - b.track || collator.compare(a.title, b.title));

    const albums = new Map<string, Album>();
    const artists = new Map<string, Artist>();
    const genres = new Map<string, Genre>();
    for (const song of this.songs) {
      // Keyed by artist and name, so two "Greatest Hits" stay separate.
      const key = JSON.stringify([song.albumArtist, song.album]);
      let artist = artists.get(song.albumArtist);
      if (!artist) artists.set(song.albumArtist, artist = { name: song.albumArtist, albums: [] });
      let album = albums.get(key);
      if (!album) {
        albums.set(key, album = { key, name: song.album, artist: song.albumArtist, songs: [] });
        artist.albums.push(album);
      }
      album.songs.push(song);
      // Songs without an album are grouped together, but one song's picture isn't right for them all.
      if (song.art && song.album !== UNKNOWN_ALBUM) album.art ??= song.art;
      let genre = genres.get(song.genre);
      if (!genre) genres.set(song.genre, genre = { name: song.genre, artists: [] });
      if (!genre.artists.includes(artist)) genre.artists.push(artist);
    }
    // A total that leaves songs out would mislead, so there is none unless every length is known.
    for (const album of albums.values()) {
      if (album.songs.every(s => s.seconds)) album.seconds = album.songs.reduce((sum, s) => sum + s.seconds!, 0);
    }
    const byName = (a: { name: string }, b: { name: string }) => collator.compare(a.name, b.name);
    this.albums = [...albums.values()].sort(byName);
    this.artists = [...artists.values()].sort(byName);
    this.genres = [...genres.values()].sort(byName);
  }

  /** Every word must appear somewhere. Ignores case and accents. */
  search(query: string): { genres: Genre[]; artists: Artist[]; albums: Album[]; songs: Song[] } {
    const words = fold(query).split(/\s+/).filter(Boolean);
    if (!words.length) return { genres: [], artists: [], albums: [], songs: [] };
    const hit = (...fields: string[]) => {
      const all = fold(fields.join(' '));
      return words.every(w => all.includes(w));
    };
    return {
      genres: this.genres.filter(g => hit(g.name)),
      artists: this.artists.filter(a => hit(a.name)),
      albums: this.albums.filter(a => hit(a.name, a.artist)),
      songs: this.songs.filter(s => hit(s.title, s.artist, s.album)),
    };
  }
}

/** Up to two initials, for albums without a picture. */
export function initials(name: string): string {
  const letters = name.split(/\s+/).map(word => /[\p{L}\p{N}]/u.exec(word)?.[0] ?? '').filter(Boolean);
  return letters.slice(0, 2).join('').toUpperCase() || '♪';
}

export function formatTime(seconds: number): string {
  if (!Number.isFinite(seconds) || seconds < 0) return '0:00';
  const s = Math.floor(seconds);
  const mm = Math.floor(s / 60) % 60, ss = String(s % 60).padStart(2, '0'), hh = Math.floor(s / 3600);
  return hh ? `${hh}:${String(mm).padStart(2, '0')}:${ss}` : `${mm}:${ss}`;
}

export function formatSize(bytes: number): string {
  if (bytes >= 1e9) return `${(bytes / 1e9).toFixed(1)} GB`;
  if (bytes >= 1e6) return `${(bytes / 1e6).toFixed(1)} MB`;
  return `${Math.ceil(bytes / 1e3)} KB`;
}
