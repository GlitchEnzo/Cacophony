import { describe, expect, it } from 'vitest';
import { formatTime, guessDetails, initials, Library, parseLibrary, parseSong, type Song } from '../src/library';

const base = 'https://music.example.com/library.json';
const song = (url: string, more: Record<string, unknown> = {}): Song => parseSong({ url, ...more }, base)!;

describe('parseSong', () => {
  it('resolves relative addresses, keeping encoded characters', () => {
    expect(song('library/100%25%20%232.mp3').url).toBe('https://music.example.com/library/100%25%20%232.mp3');
  });
  it('rejects anything that is not a web address', () => {
    for (const url of ['javascript:alert(1)', 'data:audio/mp3,x', 'file:///c:/a.mp3', '', 42, null]) {
      expect(parseSong({ url }, base)).toBeNull();
    }
    expect(parseSong(null, base)).toBeNull();
  });
  it('fills gaps and reads "3/12" as 3', () => {
    expect(song('a/01 - Intro.mp3', { track: '3/12', artist: '  ' })).toMatchObject({
      title: 'Intro', artist: 'Unknown artist', albumArtist: 'Unknown artist', album: 'Unknown album', track: 3,
    });
  });
});

it('parseLibrary skips bad records and rejects other files', () => {
  expect(parseLibrary({ songs: [{ url: 'a.mp3' }, null, 5, {}] }, base)).toHaveLength(1);
  expect(() => parseLibrary({}, base)).toThrow();
  expect(() => parseLibrary(null, base)).toThrow();
});

it('guessDetails reads common file names', () => {
  const guess = (name: string) => guessDetails('https://x.com/' + name);
  expect(guess('01_-_Hidden_Place.mp3')).toEqual({ title: 'Hidden Place', artist: '', track: 1 });
  expect(guess('Bj%C3%B6rk%20-%20Cocoon.mp3')).toEqual({ title: 'Cocoon', artist: 'Björk', track: 0 });
  expect(guess('99%.mp3').title).toBe('99%');
  expect(guess('1979.mp3')).toEqual({ title: '1979', artist: '', track: 0 });
  expect(guess('').title).toBe('Untitled');
});

describe('Library', () => {
  const library = new Library([
    song('1.mp3', { title: 'B side', artist: 'Björk', album: 'Greatest Hits', genre: 'Pop', track: 10 }),
    song('2.mp3', { title: 'A side', artist: 'Björk', album: 'Greatest Hits', genre: 'Pop', track: 2 }),
    song('3.mp3', { title: 'Other', artist: 'Queen', album: 'Greatest Hits', genre: 'Rock', track: 1 }),
    song('4.mp3', { title: 'Guest', artist: 'constructor', albumArtist: 'Various Artists', album: 'length', genre: 'Rock' }),
  ], [song('3.mp3', { title: 'Duplicate' })]);

  it('keeps same-named albums by different artists apart', () => {
    expect(library.albums.map(a => [a.name, a.artist, a.songs.length])).toEqual([
      ['Greatest Hits', 'Björk', 2], ['Greatest Hits', 'Queen', 1], ['length', 'Various Artists', 1],
    ]);
  });
  it('orders tracks by number and lets the first source win', () => {
    expect(library.albums[0]!.songs.map(s => s.title)).toEqual(['A side', 'B side']);
    expect(library.songs).toHaveLength(4);
    expect(library.songs.some(s => s.title === 'Duplicate')).toBe(false);
  });
  it('groups genres and artists', () => {
    expect(library.genres.map(g => [g.name, g.artists.map(a => a.name)])).toEqual([
      ['Pop', ['Björk']], ['Rock', ['Queen', 'Various Artists']],
    ]);
  });
  it('searches across fields, ignoring accents, case and word order', () => {
    expect(library.search('SIDE bjork').songs.map(s => s.title)).toEqual(['A side', 'B side']);
    expect(library.search('hits').albums).toHaveLength(2);
    expect(library.search('constructor').songs).toHaveLength(1);
    expect(library.search('  ').songs).toHaveLength(0);
  });
});

it('album art', () => {
  const base = 'https://music.example/library.json';
  const [a, b, c, d] = parseLibrary({ songs: [
    { url: '1.mp3', album: 'X', artist: 'A', track: 1 }, { url: '2.mp3', album: 'X', artist: 'A', track: 2, art: 'art/x.jpg' },
    { url: '3.mp3', art: 'art/loose.jpg' }, { url: '4.mp3', art: 'javascript:alert(1)' },
  ] }, base);
  expect([a, b, c, d].map(s => s!.art)).toEqual([undefined, 'https://music.example/art/x.jpg', 'https://music.example/art/loose.jpg', undefined]);
  const albums = new Library([a!, b!, c!, d!]).albums;
  expect(albums.map(x => [x.name, x.art])).toEqual([['Unknown album', undefined], ['X', 'https://music.example/art/x.jpg']]);
});
it('lengths', () => {
  const songs = [song('1.mp3', { album: 'X', seconds: 100 }), song('2.mp3', { album: 'X', seconds: 61 }), song('3.mp3', { album: 'Y', seconds: 5 }), song('4.mp3', { album: 'Y', seconds: -1 })];
  expect(songs.map(s => s.seconds)).toEqual([100, 61, 5, undefined]);
  expect(new Library(songs).albums.map(a => a.seconds)).toEqual([161, undefined]);
});
it('initials', () => {
  expect(['Night Bus', 'the wall (live) 2', '"Heroes"', 'Ágætis', '1989', '???', ''].map(initials)).toEqual(['NB', 'TW', 'H', 'Á', '1', '♪', '♪']);
});

it('formatTime', () => {
  expect([0, 9.9, 121, 3661, NaN, Infinity].map(formatTime)).toEqual(['0:00', '0:09', '2:01', '1:01:01', '0:00', '0:00']);
});
