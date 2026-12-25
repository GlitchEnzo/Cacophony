import { expect, it } from 'vitest';
import type { Song } from '../src/library';
import { resumeQueue } from '../src/session';

const library = (...ids: string[]) => new Map(ids.map(id => [id, { id } as Song]));
const resume = (ids: string[], id: string, index: number, songs: Map<string, Song>) => {
  const found = resumeQueue(ids, { id, index, time: 42 }, songs);
  return found && { ids: found.songs.map(s => s.id), index: found.index, time: found.time };
};

it('resumes the same song at the same place', () => {
  expect(resume(['a', 'b', 'c'], 'b', 1, library('a', 'b', 'c'))).toEqual({ ids: ['a', 'b', 'c'], index: 1, time: 42 });
});
it('stays on the right song when earlier ones are gone', () => {
  expect(resume(['a', 'b', 'c'], 'c', 2, library('b', 'c'))).toEqual({ ids: ['b', 'c'], index: 1, time: 42 });
});
it('moves to the start of the next song when the current one is gone', () => {
  expect(resume(['a', 'b', 'c'], 'b', 1, library('a', 'c'))).toEqual({ ids: ['a', 'c'], index: 1, time: 0 });
  expect(resume(['a', 'b'], 'b', 1, library('a'))).toEqual({ ids: ['a'], index: 0, time: 0 });
});
it('finds the song when its position no longer matches', () => {
  expect(resume(['b', 'a'], 'a', 0, library('a', 'b'))).toEqual({ ids: ['b', 'a'], index: 1, time: 42 });
});
it('resumes nothing when no songs are left', () => {
  expect(resume(['a'], 'a', 0, library())).toBeNull();
  expect(resume([], 'a', 0, library('a'))).toBeNull();
});
