import { expect, it } from 'vitest';
import { planEviction } from '../src/cache';
import type { CacheEntry } from '../src/db';

const entry = (id: string, size: number, lastPlayed: number, pinned = false): CacheEntry =>
  ({ id, file: id, type: '', size, lastPlayed, pinned });
const none = new Set<string>();

it('removes nothing when everything fits', () => {
  expect(planEviction([entry('a', 50, 1), entry('b', 50, 2)], 100, none)).toEqual([]);
});
it('removes the least recently played first, and no more than needed', () => {
  expect(planEviction([entry('new', 40, 3), entry('old', 40, 1), entry('mid', 40, 2)], 100, none)).toEqual(['old']);
});
it('never removes kept or protected songs', () => {
  const songs = [entry('kept', 40, 1, true), entry('playing', 40, 2), entry('other', 40, 3)];
  expect(planEviction(songs, 100, new Set(['playing']))).toEqual(['other']);
  expect(planEviction(songs, 79, new Set(['playing']))).toBeNull();
});
