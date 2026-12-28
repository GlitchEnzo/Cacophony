import { expect, test } from 'vitest';
import { likeness, matchTracks } from '../web/match.js';

const tracks = [
  { title: 'So What', track: 1, disc: 1, seconds: 562 },
  { title: 'Freddie Freeloader', track: 2, disc: 1, seconds: 586 },
  { title: 'Blue in Green', track: 3, disc: 1, seconds: 327 },
];

test('titles match despite accents, case and bracketed notes', () => {
  expect(likeness('FJORDUR (Remastered)', 'Fjördur')).toBe(1);
  expect(likeness('So What', 'Blue in Green')).toBeLessThan(0.3);
  expect(likeness('東京', '東京')).toBe(1);
  expect(likeness('', '')).toBe(0);
});

test('songs match by title even when their numbers are wrong', () => {
  const found = matchTracks([{ id: 'a', title: 'Blue In Green', track: '1' }, { id: 'b', title: 'so what', track: '' }], tracks);
  expect(found.get('a')).toBe(tracks[2]);
  expect(found.get('b')).toBe(tracks[0]);
});

test('an untitled song needs both its number and its length to agree', () => {
  expect(matchTracks([{ id: 'a', title: 'Track 02', track: '2', seconds: 585 }], tracks).get('a')).toBe(tracks[1]);
  expect(matchTracks([{ id: 'a', title: 'Track 02', track: '2', seconds: 200 }], tracks).size).toBe(0);
  expect(matchTracks([{ id: 'a', title: 'Track 02', track: '2' }], tracks).size).toBe(0);
});

test('a track is used once, and the disc counts', () => {
  const twice = [{ title: 'Intro', track: 1, disc: 1 }, { title: 'Intro', track: 1, disc: 2 }];
  const found = matchTracks([{ id: 'a', title: 'Intro', track: '1', disc: '2' }, { id: 'b', title: 'Intro', track: '1', disc: '1' }], twice);
  expect(found.get('a')).toBe(twice[1]);
  expect(found.get('b')).toBe(twice[0]);
  expect(matchTracks([{ id: 'a', title: 'Intro' }, { id: 'b', title: 'Intro' }], [twice[0]]).size).toBe(1);
});
