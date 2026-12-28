/** Pairs songs with an album's tracks. */

const plain = text => text.normalize('NFKD').replace(/\p{M}/gu, '').toLowerCase()
  .replace(/\(.*?\)|\[.*?\]/g, ' ').replace(/&/g, ' and ').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

/** How alike two titles are, from 0 to 1, by the pairs of letters they share. */
export function likeness(a, b) {
  const [x, y] = [plain(a) || a.trim().toLowerCase(), plain(b) || b.trim().toLowerCase()];
  if (x === y) return x ? 1 : 0;
  const pairs = text => Array.from({ length: Math.max(0, text.length - 1) }, (_, i) => text.slice(i, i + 2));
  const left = pairs(y);
  const total = pairs(x).length + left.length;
  let shared = 0;
  for (const pair of pairs(x)) {
    const at = left.indexOf(pair);
    if (at >= 0) { shared++; left.splice(at, 1); }
  }
  return total ? 2 * shared / total : 0;
}

/**
 * @param songs  [{ id, title, track, disc, seconds }]
 * @param tracks [{ title, track, disc, seconds }]
 * @returns a Map from song id to its track. Songs without a convincing match are left out.
 */
export function matchTracks(songs, tracks) {
  const pairs = [];
  for (const song of songs) {
    for (const track of tracks) {
      const title = likeness(song.title, track.title);
      const sameNumber = parseInt(song.track, 10) === track.track && (parseInt(song.disc, 10) || track.disc) === track.disc;
      const gap = song.seconds && track.seconds ? Math.abs(song.seconds - track.seconds) : null;
      const length = gap === null ? 0 : gap <= 4 ? 1 : gap <= 12 ? 0.3 : -1;
      // A title is enough by itself. Otherwise the number and the length must agree, for names like "Track 03".
      if (title >= 0.75 || (sameNumber && length === 1) || (title >= 0.45 && (sameNumber || length === 1))) {
        pairs.push({ song, track, score: title * 3 + (sameNumber ? 1 : 0) + length });
      }
    }
  }
  pairs.sort((a, b) => b.score - a.score);
  const found = new Map();
  const used = new Set();
  for (const { song, track } of pairs) {
    if (found.has(song.id) || used.has(track)) continue;
    found.set(song.id, track);
    used.add(track);
  }
  return found;
}
