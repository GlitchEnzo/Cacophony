import './style.css';
import { clearArt, pruneArt, storeArt } from './art';
import { type SaveResult, SongCache } from './cache';
import { Db } from './db';
import { type Album, type Artist, formatSize, formatTime, type Genre, guessDetails, initials, Library, parseLibrary, parseSong, type Song } from './library';
import { Player, type Repeat } from './player';
import { checkLink } from './probe';
import { lastPage, lastPageBeforeSearch, lastQueue, savePage, savePageBeforeSearch, savePlace, saveQueue } from './session';

const $ = <T extends HTMLElement>(id: string) => document.getElementById(id) as T;

type Child = Node | string | null | false;
/** Builds an element. Text is always set as text, so song tags can never inject HTML. */
function h<K extends keyof HTMLElementTagNameMap>(
  tag: K, props: Partial<HTMLElementTagNameMap[K]> = {}, ...children: Child[]
): HTMLElementTagNameMap[K] {
  const el = Object.assign(document.createElement(tag), props);
  el.append(...children.filter((c): c is Node | string => c !== null && c !== false));
  return el;
}

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`;
const message = (error: unknown) => error instanceof Error ? error.message : String(error);

const view = $('view');
const searchBox = $<HTMLInputElement>('search');

let db: Db | null = null;
let cache: SongCache | null = null;
let player: Player;
let library = new Library();
let served: Song[] = [];
let added: Song[] = [];
let libraryNote = '';

// ---------------------------------------------------------------- messages

let toastTimer = 0;
function toast(text: string): void {
  $('toast').textContent = text;
  clearTimeout(toastTimer);
  toastTimer = window.setTimeout(() => { $('toast').textContent = ''; }, 6000);
}

const saveProblem: Record<Exclude<SaveResult, 'saved' | 'aborted'>, string> = {
  full: "there isn't enough room. Raise the storage limit in Settings, or unsave other songs.",
  network: 'the download failed. Check your connection and try again.',
  'not-audio': "the link didn't return an audio file.",
};

async function keepSongs(songs: Song[]): Promise<void> {
  if (!cache) return;
  const store = cache;
  const results = await Promise.all(songs.map(async song => ({ song, result: await store.keep(song) })));
  const failed = results.filter(r => r.result !== 'saved' && r.result !== 'aborted');
  const first = failed[0];
  if (!first) return;
  const what = failed.length === 1 ? `“${first.song.title}”` : plural(failed.length, 'song');
  toast(`Couldn't save ${what}: ${saveProblem[first.result as keyof typeof saveProblem]}`);
}

// ---------------------------------------------------------------- views

const to = (...parts: string[]) => '#/' + parts.map(encodeURIComponent).join('/');

function heading(title: string, detail: string, ...actions: Child[]): HTMLElement {
  return pictureHeading(null, title, detail, ...actions);
}
function pictureHeading(picture: Child, title: string, detail: string, ...actions: Child[]): HTMLElement {
  return h('div', { className: 'heading' }, picture,
    h('div', {}, h('h1', {}, title), h('p', { className: 'quiet' }, detail)), ...actions);
}

/** An album's picture over its initials, which show when there is no picture or it can't load. */
function cover(name: string, art: string | undefined): HTMLElement {
  const box = h('span', { className: 'cover', ariaHidden: 'true' }, initials(name));
  if (art) {
    const image = h('img', { alt: '', loading: 'lazy', decoding: 'async' });
    image.onerror = () => image.remove();
    image.src = art;
    box.append(image);
  }
  return box;
}

/** Up to four of an artist's albums, overlapping in the space of one. */
function covers(albums: Album[]): HTMLElement {
  const [first, ...rest] = albums.slice(0, 4).map(a => cover(a.name, a.art));
  return first && !rest.length ? first : h('span', { className: 'covers' }, first ?? null, ...rest);
}

/** A title with quieter lines below it. */
const stack = (title: string, ...details: string[]) => h('span', { className: 'stack' },
  h('span', { className: 'title' }, title), ...details.map(line => h('span', { className: 'quiet' }, line)));

const lengthLabel = (seconds: number | undefined) => seconds ? h('span', { className: 'length' }, formatTime(seconds)) : null;

function linkRow(title: string, detail: string, href: string, picture: Child = null, seconds?: number): HTMLLIElement {
  return h('li', {}, h('a', { className: picture ? 'open pictured' : 'open', href }, picture,
    stack(title, detail), lengthLabel(seconds)));
}
const genreRow = (g: Genre) => linkRow(g.name, plural(g.artists.length, 'artist'), to('genre', g.name));
const artistRow = (a: Artist) => linkRow(a.name, plural(a.albums.length, 'album'), to('artist', a.name), covers(a.albums));
const albumRow = (a: Album) => linkRow(a.name, `${a.artist}, ${plural(a.songs.length, 'song')}`, to('album', a.artist, a.name), cover(a.name, a.art), a.seconds);

/** The song rows on screen, refreshed in place as playback and saving progress. */
interface SongRow { song: Song; row: HTMLLIElement; state: HTMLElement; keep: HTMLButtonElement }
let songRows: SongRow[] = [];

/** Numbered rows are for an album's own page, where its picture and name on each would only repeat. */
function songRow(song: Song, numbered: boolean, play: () => void): SongRow {
  const state = h('span', { className: 'state' });
  const keep = h('button', { className: 'keep', type: 'button' }, 'Save');
  keep.onclick = () => {
    if (cache?.isPinned(song.id) || isQueued(song)) void cache?.release(song.id);
    else void keepSongs([song]);
  };
  const open = h('button', { className: numbered ? 'open numbered' : 'open pictured', type: 'button', onclick: play },
    numbered ? h('span', { className: 'number' }, song.track ? String(song.track) : '') : cover(song.album, song.art),
    numbered ? stack(song.title, song.artist) : stack(song.title, song.artist, song.album),
    lengthLabel(song.seconds));
  return { song, state, keep, row: h('li', {}, open, h('div', { className: 'side' }, state, keep)) };
}

function songList(songs: Song[], numbered = false): HTMLUListElement {
  const rows = songs.map((song, index) => songRow(song, numbered, () => void player.start(songs, index)));
  songRows.push(...rows);
  return h('ul', { className: numbered ? '' : 'songs' }, ...rows.map(r => r.row));
}

const isQueued = (song: Song) => cache?.queue.some(s => s.id === song.id) ?? false;

function refreshRows(): void {
  const playing = player.current?.id;
  const queued = new Set(cache?.queue.map(s => s.id));
  for (const { song, row, state, keep } of songRows) {
    const pinned = cache?.isPinned(song.id) ?? false;
    row.classList.toggle('playing', song.id === playing);
    state.textContent = song.streamOnly ? 'Stream only'
      : cache?.has(song.id) ? (pinned ? '' : 'Cached')
      : cache?.isDownloading(song.id) ? 'Downloading…'
      : cache?.isWaiting(song.id) ? 'Waiting…' : '';
    keep.hidden = !cache || !!song.streamOnly;
    keep.setAttribute('aria-pressed', String(pinned));
    const cancel = queued.has(song.id);
    keep.setAttribute('aria-label', `${cancel ? 'Cancel saving' : 'Save'} ${song.title}`);
    keep.textContent = pinned ? 'Saved' : cancel ? 'Cancel' : 'Save';
    keep.title = cancel ? 'Stop this download' : pinned ? 'Stop saving this song. It stays cached until space is needed.' : 'Store this song and never remove it to make room';
  }
}

function albumPage(album: Album): Child[] {
  const savable = album.songs.filter(s => !s.streamOnly);
  const play = h('button', { type: 'button', className: 'primary', onclick: () => void player.start(album.songs, 0) }, 'Play album');
  const keep = h('button', { type: 'button', onclick: () => void keepSongs(savable) }, 'Save album');
  return [
    pictureHeading(cover(album.name, album.art), album.name,
      `${album.artist}, ${plural(album.songs.length, 'song')}${album.seconds ? `, ${formatTime(album.seconds)}` : ''}`,
      h('span', { className: 'row' }, play, !!cache && savable.length > 0 && keep)),
    songList(album.songs, true),
  ];
}

function group(title: string, rows: HTMLElement[] | HTMLUListElement): Child[] {
  const list = Array.isArray(rows) ? h('ul', {}, ...rows) : rows;
  return list.childElementCount ? [h('h2', { className: 'group' }, title), list] : [];
}

/** Lists the songs being saved above the stored ones, and keeps both current while it's open. */
function offlinePage(): Child[] {
  const detail = h('p', { className: 'quiet' });
  const rows = new Map<string, SongRow>();
  const section = (title: string) => {
    let songs: Song[] = [];
    const name = h('h2', { className: 'group' }, title);
    const list = h('ul', { className: 'songs' });
    const show = (now: Song[]) => {
      songs = now;
      const wanted = songs.map(song => {
        let row = rows.get(song.id);
        if (!row) rows.set(song.id, row = songRow(song, false, () => play(song)));
        return row.row;
      });
      // Only rows that change are touched, so the rest keep their place, picture and focus.
      const keep = new Set<Element>(wanted);
      for (const row of [...list.children]) if (!keep.has(row)) row.remove();
      wanted.forEach((row, i) => { if (list.children[i] !== row) list.insertBefore(row, list.children[i] ?? null); });
    };
    return { name, list, show, get songs() { return songs; } };
  };
  const queue = section('Downloading');
  const stored = section('Stored');
  const play = (song: Song) => {
    const { songs } = queue.songs.includes(song) ? queue : stored;
    void player.start(songs, songs.indexOf(song));
  };
  refreshPage = () => {
    // The library's own copy of each song has its latest details.
    queue.show((cache?.queue ?? []).map(s => library.byId.get(s.id)).filter(s => s !== undefined));
    stored.show(library.songs.filter(s => cache?.has(s.id)));
    queue.name.hidden = stored.name.hidden = !queue.songs.length;
    stored.name.hidden ||= !stored.songs.length;
    detail.textContent = [
      stored.songs.length && `${plural(stored.songs.length, 'song')} stored on this device`,
      queue.songs.length && `${plural(queue.songs.length, 'song')} to download`,
    ].filter(Boolean).join(', ') || 'Nothing is stored yet. Songs are cached as you play them, or you can save them yourself.';
    songRows = [...queue.songs, ...stored.songs].map(s => rows.get(s.id)!);
  };
  refreshPage();
  return [h('div', { className: 'heading' }, h('div', {}, h('h1', {}, 'Offline'), detail)), queue.name, queue.list, stored.name, stored.list];
}

function searchPage(query: string): Child[] {
  const found = library.search(query);
  const total = found.genres.length + found.artists.length + found.albums.length + found.songs.length;
  return [
    heading(`Search: ${query}`, total ? plural(total, 'result') : 'Nothing matches. Try fewer or shorter words.'),
    ...group('Genres', found.genres.map(genreRow)), ...group('Artists', found.artists.map(artistRow)),
    ...group('Albums', found.albums.map(albumRow)), ...group('Songs', songList(found.songs)),
  ];
}

function settingsPage(): Child[] {
  const page: Child[] = [heading('Settings', 'Everything here applies to this browser only.')];

  if (cache) {
    const store = cache;
    const usage = h('p');
    const bar = h('progress', { max: store.cap, value: store.used });
    const quota = h('p', { className: 'quiet' });
    const cap = h('input', { type: 'number', min: '0.1', step: '0.1', value: String(store.cap / 1e9), ariaLabel: 'Storage limit in gigabytes' });
    const protect = h('button', { type: 'button' }, 'Ask the browser to protect stored songs');
    const protection = h('p', { className: 'quiet' });
    const refresh = async () => {
      usage.textContent = `${plural(store.count, 'song')} stored: ${store.pinnedCount} saved (${formatSize(store.pinnedSize)}) and ` +
        `${store.count - store.pinnedCount} cached (${formatSize(store.used - store.pinnedSize)}). Using ${formatSize(store.used)} of ${formatSize(store.cap)}.`;
      bar.max = store.cap;
      bar.value = store.used;
      const { quota: total = 0, usage: used = 0 } = await navigator.storage.estimate();
      quota.textContent = `The browser would let this site use up to about ${formatSize(total)} (${formatSize(used)} used so far).`;
      const safe = await navigator.storage.persisted();
      protect.hidden = safe;
      protection.textContent = safe
        ? 'Protected: the browser won’t remove stored songs when the disk gets full.'
        : 'Not protected: the browser may remove stored songs when the disk gets full. They would stream again as needed.';
    };
    refreshPage = () => void refresh();
    protect.onclick = async () => {
      if (!await navigator.storage.persist()) toast('The browser said no for now. Installing the app or using it more often usually helps.');
      await refresh();
    };
    const form = h('form', { className: 'row' }, h('label', { className: 'row' }, 'Use at most', cap, 'GB'), h('button', { type: 'submit' }, 'Save limit'));
    form.onsubmit = async event => {
      event.preventDefault();
      const ok = await store.setCap(cap.valueAsNumber * 1e9);
      toast(ok ? 'Storage limit saved.' : `Your saved songs already use ${formatSize(store.pinnedSize)}. Choose a higher limit or unsave some.`);
    };
    const clear = h('button', { type: 'button' }, 'Remove all stored songs');
    clear.onclick = async () => {
      if (!confirm('Remove every stored song from this device, both cached and saved? Your library stays, and songs will stream again.')) return;
      player.stop();
      await store.clear();
      await clearArt();
    };
    page.push(h('section', { className: 'panel' }, h('h2', {}, 'Storage'), usage, bar,
      h('p', { className: 'quiet' }, 'Songs are cached as you play them, and the least recently played make room for new ones. Saved songs are never removed to make room.'),
      quota, form, protection, h('div', { className: 'row' }, protect, clear)));
    void refresh();
  } else {
    page.push(h('section', { className: 'panel' }, h('h2', {}, 'Storage'),
      h('p', {}, "This browser isn't letting the player store songs, so everything streams. Private windows often cause this.")));
  }

  const file = h('input', { type: 'file', accept: '.json,application/json', hidden: true });
  file.onchange = async () => {
    const chosen = file.files?.[0];
    file.value = '';
    if (!chosen) return;
    try {
      const songs = parseLibrary(JSON.parse(await chosen.text()), document.baseURI).filter(s => !library.byId.has(s.id));
      await saveAdded(songs);
      toast(songs.length ? `Imported ${plural(songs.length, 'song')}.` : 'No new songs in that file.');
    } catch (error) { toast(`Couldn't import that file: ${message(error)}`); }
  };
  const exportButton = h('button', { type: 'button', disabled: !added.length }, 'Export');
  exportButton.onclick = () => {
    const url = URL.createObjectURL(new Blob([JSON.stringify({ songs: added }, null, 2)], { type: 'application/json' }));
    h('a', { href: url, download: 'cacophony-added-songs.json' }).click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  };
  // First, so adding a song doesn't need scrolling.
  page.splice(1, 0, h('section', { className: 'panel' },
    h('h2', {}, 'Songs you added'),
    h('p', { className: 'quiet' }, 'This list exists only in this browser. Export it to move it to another device.'),
    h('div', { className: 'row' },
      h('button', { type: 'button', className: 'primary', onclick: () => openAddDialog() }, 'Add song'),
      h('button', { type: 'button', onclick: () => file.click() }, 'Import'), exportButton, file),
    h('ul', {}, ...added.map(song => h('li', {},
      h('div', { className: 'open' }, stack(song.title, song.url)),
      h('button', { type: 'button', className: 'keep', ariaLabel: `Remove ${song.title}`, onclick: () => void removeAdded(song) }, 'Remove'))))));
  return page;
}
/** Brings the open page up to date when what's stored, or downloading, changes. */
let refreshPage: () => void = () => {};

let pageBeforeSettings = lastPage() || '#/genres';
let pageBeforeSearch = lastPageBeforeSearch() || '#/genres';

function render(): void {
  let parts: string[];
  try { parts = location.hash.replace(/^#\/?/, '').split('/').map(decodeURIComponent); } catch { parts = []; }
  const [page = '', first = '', second = ''] = parts;
  songRows = [];
  refreshPage = () => {};

  const missing = () => [heading('Not found', "This isn't in your library any more.")];
  let content: Child[];
  let tab = page;
  switch (page) {
    case 'artists': content = [heading('Artists', plural(library.artists.length, 'artist')), h('ul', {}, ...library.artists.map(artistRow))]; break;
    case 'albums': content = [heading('Albums', plural(library.albums.length, 'album')), h('ul', {}, ...library.albums.map(albumRow))]; break;
    case 'songs': content = [heading('Songs', plural(library.songs.length, 'song')), songList(library.songs)]; break;
    case 'offline': content = offlinePage(); break;
    case 'genre': {
      tab = 'genres';
      const genre = library.genres.find(g => g.name === first);
      content = genre ? [heading(genre.name, plural(genre.artists.length, 'artist')), h('ul', {}, ...genre.artists.map(artistRow))] : missing();
      break;
    }
    case 'artist': {
      tab = 'artists';
      const artist = library.artists.find(a => a.name === first);
      content = artist ? [heading(artist.name, plural(artist.albums.length, 'album')), h('ul', {}, ...artist.albums.map(albumRow))] : missing();
      break;
    }
    case 'album': {
      tab = 'albums';
      const album = library.albums.find(a => a.artist === first && a.name === second);
      content = album ? albumPage(album) : missing();
      break;
    }
    case 'search': content = searchPage(first); break;
    case 'settings': content = settingsPage(); break;
    default:
      tab = 'genres';
      content = [heading('Genres', plural(library.genres.length, 'genre')), h('ul', {}, ...library.genres.map(genreRow))];
  }
  if (!library.songs.length && page !== 'settings') {
    content = [heading('No songs yet', ''), h('p', { className: 'empty' }, libraryNote || 'Loading your library…')];
  }
  if (page !== 'search') searchBox.value = '';
  else if (document.activeElement !== searchBox) searchBox.value = first;
  for (const link of document.querySelectorAll<HTMLAnchorElement>('nav a')) {
    if (link.hash === `#/${tab}`) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
  }
  // The gear opens Settings, and from there leads back to the page before it.
  const inSettings = page === 'settings';
  if (!inSettings) savePage(pageBeforeSettings = location.hash || '#/genres');
  const gear = $<HTMLAnchorElement>('settings-link');
  gear.href = inSettings ? pageBeforeSettings : '#/settings';
  gear.title = gear.ariaLabel = inSettings ? 'Close settings' : 'Settings';
  gear.classList.toggle('on', inSettings);
  view.replaceChildren(...content.filter((c): c is Node | string => !!c));
  refreshRows();
}

// ---------------------------------------------------------------- player bar

let seeking = false;
function refreshPlayer(): void {
  const { audio, current } = player;
  const playing = !!current && !audio.paused;
  $('now-title').textContent = current?.title ?? 'Nothing playing';
  $('now-detail').textContent = current?.artist ?? 'Pick a song to start';
  $('now-album').textContent = current?.album ?? '';
  $('toggle').classList.toggle('on', playing);
  $('toggle').setAttribute('aria-label', playing ? 'Pause' : 'Play');
  const length = current && Number.isFinite(audio.duration) ? audio.duration : 0;
  const seek = $<HTMLInputElement>('seek');
  seek.max = String(length);
  if (!seeking) seek.value = String(current ? audio.currentTime : 0);
  seek.setAttribute('aria-valuetext', `${formatTime(+seek.value)} of ${formatTime(length)}`);
  $('elapsed').textContent = formatTime(+seek.value);
  $('duration').textContent = formatTime(length);
  document.title = current ? `${current.title} - Cacophony` : 'Cacophony';
}

const repeatLabels: Record<Repeat, string> = { off: 'Repeat: off', all: 'Repeat: all songs', one: 'Repeat: this song' };
function setRepeat(repeat: Repeat): void {
  player.repeat = repeat;
  const button = $('repeat');
  button.dataset.mode = repeat;
  button.title = button.ariaLabel = repeatLabels[repeat];
}

/** The speaker button, and the slider that pops up from it. */
function connectVolume(): void {
  const box = $('volume-box');
  const button = $('volume-toggle');
  const popup = $('volume-popup');
  const volume = $<HTMLInputElement>('volume');
  const show = (open: boolean) => {
    popup.hidden = !open;
    button.ariaExpanded = String(open);
  };
  const refresh = () => button.classList.toggle('muted', +volume.value === 0);

  button.onclick = () => { show(!!popup.hidden); if (!popup.hidden) volume.focus(); };
  volume.oninput = () => { player.audio.volume = +volume.value; refresh(); };
  volume.onchange = () => void db?.put('settings', { id: 'volume', value: +volume.value });
  box.onkeydown = event => { if (event.key === 'Escape' && !popup.hidden) { show(false); button.focus(); } };
  // Clicking or tabbing anywhere else puts it away.
  document.addEventListener('pointerdown', event => { if (!box.contains(event.target as Node)) show(false); });
  box.addEventListener('focusout', event => { if (event.relatedTarget && !box.contains(event.relatedTarget as Node)) show(false); });

  volume.value = String(player.audio.volume);
  refresh();
}

function connectControls(): void {
  let shownId: string | undefined;
  let shownArt: string | undefined;
  player.onChange = () => {
    refreshPlayer();
    const { current } = player;
    if (current?.id === shownId && current?.art === shownArt) return;
    shownId = current?.id;
    shownArt = current?.art;
    const box = $('now-cover');
    box.hidden = !current;
    box.replaceChildren(...current ? [cover(current.album, current.art)] : []);
    refreshRows();
  };
  player.onProblem = toast;
  player.audio.addEventListener('loadedmetadata', () => void learnLength());
  $('toggle').onclick = () => player.toggle();
  $('next').onclick = () => void player.next();
  $('previous').onclick = () => void player.previous();
  $('repeat').onclick = () => {
    setRepeat(({ off: 'all', all: 'one', one: 'off' } as const)[player.repeat]);
    void db?.put('settings', { id: 'repeat', value: player.repeat });
  };
  const seek = $<HTMLInputElement>('seek');
  seek.oninput = () => { seeking = true; $('elapsed').textContent = formatTime(+seek.value); };
  seek.onchange = () => { seeking = false; player.seek(+seek.value); };
  connectVolume();

  searchBox.oninput = () => {
    const query = searchBox.value.trim();
    const isSearch = (hash: string) => hash.startsWith('#/search/');
    if (isSearch(location.hash)) {
      // One history entry per search, not one per letter. Clearing the box leads back to where the search began.
      history.replaceState(null, '', query ? to('search', query) : pageBeforeSearch);
      render();
      if (!query) view.scrollTop = 0;
    } else if (query) {
      // From Settings, go back to the page before it, unless that was itself a search.
      const from = location.hash === '#/settings' ? pageBeforeSettings : location.hash;
      if (!isSearch(from)) savePageBeforeSearch(pageBeforeSearch = from);
      location.hash = to('search', query);
    }
  };
  document.addEventListener('keydown', event => {
    const target = event.target as HTMLElement;
    if (event.key === ' ' && !target.closest('input, button, a, dialog')) { event.preventDefault(); player.toggle(); }
  });
}

// ---------------------------------------------------------------- remembering the session

function rememberPlace(): void {
  const { current, index, position } = player;
  if (current) savePlace({ id: current.id, index, time: position });
}

function rememberSession(): void {
  let queue = player.queue;
  let index = player.index;
  let savedAt = 0;
  const refresh = player.onChange;
  player.onChange = () => {
    refresh();
    const moved = player.queue !== queue || player.index !== index;
    if (player.queue !== queue) saveQueue(queue = player.queue);
    index = player.index;
    // Now and then while playing too, in case the browser is killed without warning.
    if (moved || Date.now() - savedAt > 5000) { savedAt = Date.now(); rememberPlace(); }
  };
  window.addEventListener('pagehide', rememberPlace);
  document.addEventListener('visibilitychange', () => { if (document.hidden) rememberPlace(); });
}

function restoreQueue(): void {
  if (player.current) return;
  const last = lastQueue(library.byId);
  if (last) void player.restore(last.songs, last.index, last.time);
}

// ---------------------------------------------------------------- adding songs

function rebuild(): void {
  library = new Library(served, added);
  player.updateSongs(library.byId);
  render();
}

/** Songs on the device have their album art there too, so both show offline. */
function storeSongArt(): void {
  void storeArt(library.songs.filter(s => cache?.has(s.id)).map(s => s.art)).catch(() => {});
}

async function saveAdded(songs: Song[]): Promise<void> {
  if (!db) throw new Error("this browser isn't letting the player store anything.");
  const marked = songs.map(s => ({ ...s, added: true }));
  await db.put('added', ...marked);
  added = [...added, ...marked];
  rebuild();
}

/** Songs added before lengths were shown get theirs the first time they play. */
async function learnLength(): Promise<void> {
  const { current, audio } = player;
  const song = added.find(s => s.id === current?.id);
  if (!song || song.seconds || !Number.isFinite(audio.duration) || audio.duration < 1) return;
  song.seconds = Math.round(audio.duration);
  await db?.put('added', song);
  rebuild();
}

async function removeAdded(song: Song): Promise<void> {
  if (player.current?.id === song.id) player.stop();
  await db?.delete('added', song.id);
  added = added.filter(s => s.id !== song.id);
  if (!served.some(s => s.id === song.id)) await cache?.remove(song.id);
  rebuild();
}

let openAddDialog: () => void = () => {};

function connectAddDialog(): void {
  const dialog = $<HTMLDialogElement>('add-dialog');
  const form = $<HTMLFormElement>('add-form');
  const details = $<HTMLFieldSetElement>('add-details');
  const status = $('add-status');
  const submit = $<HTMLButtonElement>('add-submit');
  const field = (name: string) => form.elements.namedItem(name) as HTMLInputElement;
  let checked: { url: string; cacheable: boolean; seconds: number } | null = null;
  let attempt = 0;

  const reset = () => {
    attempt++;
    checked = null;
    details.hidden = details.disabled = true;
    submit.disabled = false;
    submit.textContent = 'Check link';
    status.textContent = '';
  };
  // Reset on opening, not on "close": browsers can deliver that event after the dialog has been reopened.
  openAddDialog = () => { form.reset(); reset(); dialog.showModal(); };
  $('add-cancel').onclick = () => dialog.close();
  field('url').oninput = reset;

  form.onsubmit = async event => {
    event.preventDefault();
    if (checked) {
      const song = parseSong({
        url: checked.url, streamOnly: !checked.cacheable, seconds: checked.seconds, title: field('title').value, artist: field('artist').value,
        album: field('album').value, genre: field('genre').value, track: field('track').value,
      }, document.baseURI);
      if (!song) return;
      try {
        await saveAdded([song]);
        dialog.close();
        toast(`Added “${song.title}”.`);
      } catch (error) { status.textContent = `Couldn't add this song: ${message(error)}`; }
      return;
    }

    const parsed = parseSong({ url: field('url').value }, document.baseURI);
    if (!parsed) { status.textContent = 'Use a link that starts with https://.'; return; }
    if (library.byId.has(parsed.id)) { status.textContent = 'This song is already in your library.'; return; }
    const mine = ++attempt;
    submit.disabled = true;
    status.textContent = 'Checking the link…';
    const result = await checkLink(parsed.url);
    if (mine !== attempt) return; // closed or edited meanwhile
    submit.disabled = false;
    if (!result.ok) { status.textContent = result.message; return; }

    checked = { url: parsed.url, cacheable: result.cacheable, seconds: result.seconds };
    status.textContent = result.cacheable
      ? 'This song can play and be stored for offline use.'
      : "This song can play, but its server doesn't allow storing it, so it will always stream.";
    const guess = guessDetails(parsed.url);
    field('title').value = guess.title;
    field('artist').value = guess.artist;
    field('track').value = guess.track ? String(guess.track) : '';
    details.hidden = details.disabled = false;
    submit.textContent = 'Add song';
    field('title').focus();
  };
}

// ---------------------------------------------------------------- start

async function loadLibrary(): Promise<void> {
  const address = new URL('library.json', document.baseURI).href;
  try {
    const response = await fetch(address, { cache: 'no-cache' });
    if (!response.ok) throw new Error(response.status === 404 ? 'library.json is missing. Run scan.php on the server to create it.' : `The server answered with error ${response.status}.`);
    const data: unknown = await response.json().catch(() => { throw new Error('library.json isn’t valid. Run scan.php again.'); });
    served = parseLibrary(data, address);
    libraryNote = 'The library is empty. Put music in the library folder and run scan.php, or add a song by its link in Settings.';
    rebuild();
    void db?.put('settings', { id: 'library', value: data });
    await cache?.reconcile(library.byId);
    storeSongArt();
    if (served.length) await pruneArt(new Set(library.songs.map(s => s.art))).catch(() => {});
  } catch (error) {
    libraryNote = `Couldn't load the library. ${message(error)}`;
    if (served.length) toast(navigator.onLine ? `Showing the last copy of your library. ${message(error)}` : 'You’re offline. Showing the last copy of your library.');
    rebuild();
  }
}

/** Carries on saving what an earlier visit didn't finish. Only one tab at a time does, so nothing downloads twice. */
function resumeSaving(): void {
  if (!cache) return;
  const store = cache;
  void navigator.locks.request('cacophony-saving', async () => {
    const songs = (await store.unfinished()).map(id => library.byId.get(id)).filter(s => s !== undefined);
    void keepSongs(songs);
    return new Promise<never>(() => {}); // holds the lock until this tab closes
  }).catch((error: unknown) => console.warn("Couldn't resume saving", error));
}

async function start(): Promise<void> {
  try {
    db = await Db.open();
    added = await db.all('added');
    const last = await db.setting<unknown>('library', null);
    if (last) served = parseLibrary(last, new URL('library.json', document.baseURI).href);
  } catch (error) { console.warn('Storage unavailable', error); }
  try {
    if (db) cache = await SongCache.open(db);
  } catch (error) { console.warn('Song cache unavailable', error); }

  player = new Player(cache);
  const volume = await db?.setting('volume', 1).catch(() => 1) ?? 1;
  // iPhones and iPads leave volume to the hardware buttons and ignore this setting, so hide the bar there.
  player.audio.volume = 0.5;
  $('volume-box').hidden = player.audio.volume !== 0.5;
  player.audio.volume = volume;
  setRepeat(await db?.setting<Repeat>('repeat', 'off').catch(() => 'off' as const) ?? 'off');
  if (cache) {
    let due = false;
    cache.onChange = () => {
      // Saving an album reports every song at once, which needs only one refresh.
      if (due) return;
      due = true;
      queueMicrotask(() => { due = false; refreshPage(); refreshRows(); storeSongArt(); });
    };
  }
  connectControls();
  rememberSession();
  connectAddDialog();
  window.addEventListener('hashchange', () => { render(); view.scrollTop = 0; });
  // A link to a particular page wins over the last one visited.
  if (location.hash.length < 3) history.replaceState(null, '', lastPage() || '#/genres');
  rebuild();
  restoreQueue();
  await loadLibrary();
  restoreQueue(); // for when there was no earlier copy of the library
  resumeSaving();
}

void start();
if (import.meta.env.PROD && 'serviceWorker' in navigator) {
  navigator.serviceWorker.register('./sw.js').catch((error: unknown) => console.warn('Offline start unavailable', error));
}
