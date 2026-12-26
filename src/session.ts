/**
 * Remembers the page, queue and place in the song between visits.
 * Uses localStorage because it saves instantly, even while the page is closing.
 */
import type { Song } from './library';

export interface Place { id: string; index: number; time: number }
export interface Resume { songs: Song[]; index: number; time: number }

/** Matches a remembered queue to today's library. Songs that are gone are skipped. */
export function resumeQueue(ids: string[], place: Place, library: Map<string, Song>): Resume | null {
  // Another tab may have replaced the queue since the place was saved.
  const at = ids[place.index] === place.id ? place.index : ids.indexOf(place.id);
  const songs: Song[] = [];
  let index = 0;
  ids.forEach((id, i) => {
    const song = library.get(id);
    if (!song) return;
    if (i < at) index++;
    songs.push(song);
  });
  if (!songs.length) return null;
  index = Math.min(index, songs.length - 1);
  return { songs, index, time: songs[index]!.id === place.id ? place.time : 0 };
}

/** Other sites on the same address share this storage, so the names carry a prefix. */
function write(name: string, value: unknown): void {
  try { localStorage.setItem(`cacophony.${name}`, JSON.stringify(value)); } catch { /* blocked or full: just don't remember */ }
}
function read(name: string): unknown {
  try { return JSON.parse(localStorage.getItem(`cacophony.${name}`) ?? 'null'); } catch { return null; }
}

export const savePage = (hash: string): void => write('page', hash);
export const savePageBeforeSearch = (hash: string): void => write('before-search', hash);
export const saveQueue = (songs: Song[]): void => write('queue', songs.map(s => s.id));
export const savePlace = (place: Place): void => write('place', place);

function readPage(name: string): string {
  const page = read(name);
  return typeof page === 'string' && page.startsWith('#/') ? page : '';
}
export const lastPage = (): string => readPage('page');
export const lastPageBeforeSearch = (): string => readPage('before-search');
export function lastQueue(library: Map<string, Song>): Resume | null {
  const ids = read('queue');
  const place = read('place') as Place | null;
  return Array.isArray(ids) && place ? resumeQueue(ids, place, library) : null;
}
