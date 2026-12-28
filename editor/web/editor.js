import { likeness, matchTracks } from './match.js';

const token = document.querySelector('meta[name=token]').content;
const view = document.getElementById('view');
/** Fields that songs of an album usually share, and those that differ. */
const SHARED = { album: 'Album', albumArtist: 'Album artist', genre: 'Genre', year: 'Year' };
const OWN = { disc: 'Disc', track: 'Track', title: 'Title', artist: 'Artist' };

let songs = [];
let grouping = 'albums';
let filter = '';
/** The album or folder being edited, or null while the list is showing. */
let page = null;
let busy = false;

// ---------------------------------------------------------------- helpers

/** Makes an element. Text is always added as text, so a tag can never become part of the page. */
function make(name, attributes = {}, ...children) {
  const element = document.createElement(name);
  for (const [key, value] of Object.entries(attributes)) {
    if (key.startsWith('on')) element.addEventListener(key.slice(2), value);
    else if (key in element && key !== 'list') element[key] = value;
    else element.setAttribute(key, value);
  }
  element.append(...children.filter(child => child !== null && child !== undefined));
  return element;
}

async function ask(action, details = {}) {
  let response;
  try {
    response = await fetch('index.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Token': token }, body: JSON.stringify({ do: action, ...details }),
    });
  } catch { throw new Error('Couldn’t reach the server. Check your connection.'); }
  const data = await response.json().catch(() => null);
  if (!response.ok || !data) throw new Error(data?.error ?? `The server answered with error ${response.status}.`);
  return data;
}

let toastTimer;
function toast(text) {
  document.getElementById('toast').textContent = text;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { document.getElementById('toast').textContent = ''; }, 7000);
}

const count = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;
const compare = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' }).compare;

// ---------------------------------------------------------------- list

function groups() {
  const found = new Map();
  for (const song of songs) {
    const by = song.albumArtist ?? song.artist ?? '';
    const isFolder = grouping === 'folders';
    const key = isFolder ? song.folder : `${by}\n${song.album ?? ''}`;
    if (!found.has(key)) {
      const folder = song.folder.split('/').slice(1).join('/');
      found.set(key, {
        key, songs: [],
        name: isFolder ? (folder === '.' ? 'Top folder' : folder) : song.album || 'No album',
        detail: isFolder ? '' : by || 'Unknown artist',
      });
    }
    found.get(key).songs.push(song);
  }
  return [...found.values()].sort((a, b) => compare(a.detail, b.detail) || compare(a.name, b.name));
}

/** Counts changes to art, so that a picture already on show is asked for again. */
let artVersion = 0;
const pictureUrl = song => `index.php?picture=${encodeURIComponent(song.id)}&v=${artVersion}`;

/** Up to two initials, for albums without a picture. The player does the same. */
const initials = name => name.split(/\s+/).map(word => /[\p{L}\p{N}]/u.exec(word)?.[0] ?? '').filter(Boolean)
  .slice(0, 2).join('').toUpperCase() || '♪';

/** Loads pictures as they come near the screen, a few at a time so that a small server can keep up. */
const waiting = new Set();
let loading = 0;
function loadPictures() {
  for (const box of waiting) {
    if (loading >= 4) return;
    waiting.delete(box);
    loading++;
    const image = make('img', { alt: '' });
    const done = () => { loading--; loadPictures(); };
    image.addEventListener('load', done);
    image.addEventListener('error', () => { image.remove(); done(); });
    image.src = box.dataset.src;
    box.append(image);
  }
}
const nearby = new IntersectionObserver(entries => {
  for (const { target, isIntersecting } of entries) {
    if (isIntersecting) { waiting.add(target); nearby.unobserve(target); }
  }
  loadPictures();
}, { rootMargin: '300px' });

/** Pictures of a list that's no longer on show shouldn't hold up anything else. */
function forgetPictures() {
  nearby.disconnect();
  waiting.clear();
}

function thumbnail(group) {
  const box = make('span', { className: 'cover', 'aria-hidden': 'true' }, initials(grouping === 'folders' ? group.name.split('/').pop() : group.name));
  box.dataset.src = `${pictureUrl(group.songs[0])}&small=1`;
  nearby.observe(box);
  return box;
}

function showList() {
  stopListening();
  page = null;
  document.title = 'Cacophony tag editor';
  forgetPictures();
  const all = groups();
  const rows = new Map(); // kept while searching, so that pictures don't load again
  const list = make('ul');
  const note = make('p', { className: 'quiet' });
  const fill = () => {
    const words = filter.toLowerCase().split(/\s+/).filter(Boolean);
    const shown = all.filter(group => {
      const text = [group.name, group.detail, ...group.songs.map(s => `${s.title} ${s.artist ?? ''} ${s.file}`)].join(' ').toLowerCase();
      return words.every(word => text.includes(word));
    });
    list.replaceChildren(...shown.map(group => {
      if (!rows.has(group)) {
        rows.set(group, make('li', {}, make('button', { className: 'open', onclick: () => open(group) }, thumbnail(group),
          make('span', { className: 'stack' }, make('span', { className: 'name' }, group.name),
            make('span', { className: 'quiet' }, [group.detail, count(group.songs.length, 'song')].filter(Boolean).join(' · '))))));
      }
      return rows.get(group);
    }));
    note.textContent = shown.length ? '' : songs.length ? 'Nothing matches.' : 'There are no songs in the music folders.';
  };
  const choose = (value, label) => make('button', {
    'aria-pressed': String(grouping === value), onclick: () => { grouping = value; showList(); },
  }, label);
  view.replaceChildren(
    make('header', {}, make('h1', {}, 'Tag editor'),
      make('div', { className: 'row' }, choose('albums', 'Albums'), choose('folders', 'Folders'),
        make('input', { type: 'search', placeholder: 'Search', 'aria-label': 'Search', value: filter, oninput: e => { filter = e.target.value; fill(); } }))),
    list, note);
  fill();
}

// ---------------------------------------------------------------- one album or folder

async function open(group) {
  stopListening();
  forgetPictures();
  const list = [...group.songs].sort((a, b) => (a.disc ?? 1) - (b.disc ?? 1) || (a.track ?? 999) - (b.track ?? 999) || compare(a.file, b.file));
  const current = page = { name: group.name, detail: group.detail, songs: [], art: null, genres: [], results: null, query: null, shared: {} };
  history.pushState({ editing: true }, '');
  view.replaceChildren(make('p', { className: 'quiet' }, 'Reading the songs…'));
  try {
    for (const song of list) {
      const details = await ask('open', { id: song.id });
      if (page !== current) return; // went back meanwhile
      current.songs.push({ ...song, ...details, edits: {}, on: !details.problem });
    }
  } catch (error) {
    if (page === current) { showList(); toast(error.message); }
    return;
  }
  document.title = `${group.name} – tag editor`;
  scrollTo(0, 0);
  showPage();
}

const value = (song, field) => song.edits[field] ?? song.fields[field];
const chosen = () => page.songs.filter(song => song.on && song.fields);
const changed = () => page.songs.filter(song => Object.keys(song.edits).length);

function setEdit(song, field, text) {
  if (text === song.fields[field]) delete song.edits[field];
  else song.edits[field] = text;
}

function field(label, name, getValue, before, onChange, disabled = false) {
  const was = make('button', { className: 'was', title: 'Put this back' });
  const input = make('input', { 'aria-label': label, disabled, autocomplete: 'off', spellcheck: false });
  if (name === 'genre') input.setAttribute('list', 'genres');
  const update = () => {
    const now = getValue();
    if (document.activeElement !== input) input.value = now ?? '';
    input.placeholder = now === null ? 'Several values' : '';
    const old = before();
    was.hidden = old === null;
    input.classList.toggle('changed', old !== null);
    was.textContent = `was: ${old || 'blank'}`;
  };
  input.addEventListener('input', () => { onChange(input.value.trim()); refresh(); });
  input.addEventListener('blur', update);
  was.addEventListener('click', () => { onChange(null); refresh(); });
  updates.push(update);
  update();
  return make('div', { className: `field ${name}` }, input, was);
}

/** Bring the page up to date without rebuilding it, which would lose the cursor's place. */
let updates = [];
function refresh() { for (const update of updates) update(); }

function sharedField(name, label) {
  const all = () => new Set(chosen().map(song => value(song, name)));
  const getValue = () => all().size > 1 ? null : [...all()][0] ?? '';
  const before = () => {
    const edited = chosen().filter(song => name in song.edits);
    if (!edited.length) return null;
    return [...new Set(edited.map(song => song.fields[name] || 'blank'))].join(', ');
  };
  const onChange = text => {
    for (const song of chosen()) {
      if (text === null) delete song.edits[name];
      else setEdit(song, name, text);
    }
  };
  return make('div', { className: 'labelled' }, make('span', {}, label), field(label, name, getValue, before, onChange));
}

// ---------------------------------------------------------------- listening

const audio = new Audio();
/** The song in the player, whether or not it's paused, or null. */
let listening = null;
/** Changes when the song does on the server, so that the browser doesn't join an old copy to a new one. */
let audioVersion = 0;
/** The controls on the page, by song id. */
let controls = new Map();

function playPause(song) {
  if (listening?.id === song.id) {
    if (audio.paused) void play(); else audio.pause();
    return;
  }
  listening = song;
  load(0);
  void play();
}

function load(from) {
  audio.src = `index.php?listen=${encodeURIComponent(listening.id)}&v=${audioVersion}`;
  if (from) audio.currentTime = from;
}

async function play() {
  // Choosing another song before this one starts also counts as a failure, but not one to report.
  try { await audio.play(); } catch (error) {
    if (error.name === 'AbortError') return;
    toast('The song couldn’t be played.');
    stopListening();
  }
}

function stopListening() {
  if (!listening) return;
  listening = null;
  audio.pause();
  audio.removeAttribute('src');
  audio.load();
  showListening();
}

/** After an edit, carries on from the same place in the new file. */
function keepListening(id) {
  audioVersion++;
  if (listening?.id !== id) return;
  const wasPlaying = !audio.paused;
  load(audio.currentTime);
  if (wasPlaying) void play();
}

const clock = seconds => `${Math.floor(seconds / 60)}:${String(Math.floor(seconds % 60)).padStart(2, '0')}`;

function showListening() {
  for (const [id, { button, name, line, seek, time }] of controls) {
    const isThis = listening?.id === id;
    const isPlaying = isThis && !audio.paused;
    button.classList.toggle('on', isPlaying);
    button.setAttribute('aria-label', `${isPlaying ? 'Pause' : 'Play'} ${name}`);
    line.hidden = !isThis;
    if (!isThis) continue;
    const length = Number.isFinite(audio.duration) ? audio.duration : 0;
    seek.max = String(length || 1);
    if (!seek.matches(':active')) seek.value = String(audio.currentTime);
    seek.setAttribute('aria-valuetext', clock(audio.currentTime));
    time.textContent = `${clock(audio.currentTime)} / ${length ? clock(length) : '–:––'}`;
  }
}
for (const event of ['play', 'pause', 'ended', 'timeupdate', 'durationchange', 'seeked']) audio.addEventListener(event, showListening);

function listenButton(song) {
  const button = make('button', { className: 'play', type: 'button', onclick: () => playPause(song) });
  const seek = make('input', { type: 'range', min: '0', step: 'any', 'aria-label': `Place in ${song.file}`, oninput: () => { audio.currentTime = Number(seek.value); } });
  const time = make('span', { className: 'quiet' });
  const line = make('div', { className: 'listening', hidden: true }, seek, time);
  controls.set(song.id, { button, name: song.file, line, seek, time });
  return { button, line };
}

// ---------------------------------------------------------------- the songs

function songRow(song) {
  const { button, line } = listenButton(song);
  const tick = make('input', { type: 'checkbox', checked: song.on, disabled: !song.fields, 'aria-label': `Include ${song.file}`, onchange: () => { song.on = tick.checked; showPage(); } });
  const cells = Object.entries(OWN).map(([name, label]) => make('td', {}, song.fields
    ? field(`${label} of ${song.file}`, name, () => value(song, name), () => name in song.edits ? song.fields[name] : null,
      text => { if (text === null) delete song.edits[name]; else setEdit(song, name, text); })
    : make('span', { className: 'quiet' }, String(song[name] ?? ''))));
  const undo = song.undo
    ? make('button', { className: 'small', disabled: busy, onclick: () => run('Putting back the earlier tags…', () => undoSong(song)) }, 'Undo last save') : null;
  return make('tr', {},
    make('td', {}, tick), make('td', {}, button), ...cells,
    make('td', { className: 'file' }, make('span', { className: 'quiet' }, song.file), line, song.problem ? make('span', { className: 'problem' }, song.problem) : null, undo));
}

function showPage() {
  updates = [];
  controls = new Map();
  const count1 = chosen().length;
  const saveButton = make('button', { className: 'primary', onclick: saveAll });
  const discard = make('button', { onclick: () => { for (const song of page.songs) song.edits = {}; showPage(); } }, 'Discard changes');
  updates.push(() => {
    const n = changed().length;
    saveButton.textContent = n ? `Save changes to ${count(n, 'song')}` : 'No changes to save';
    saveButton.disabled = busy || !n;
    discard.hidden = !n;
    discard.disabled = busy;
  });
  const first = page.songs[0];
  const genres = [...new Set(songs.map(song => song.genre).filter(Boolean))].sort(compare);
  const picture = make('img', { alt: 'Current album art', src: pictureUrl(first) });
  picture.addEventListener('error', () => picture.replaceWith(make('div', { className: 'no-art quiet' }, 'No art')));
  const coverSong = page.songs.find(song => song.undoCover);

  view.replaceChildren(
    make('header', {}, make('button', { onclick: () => history.back() }, '← Back'),
      make('div', { className: 'title' }, make('h1', {}, page.name), make('span', { className: 'quiet' }, page.detail)),
      make('div', { className: 'row' }, discard, saveButton)),
    make('div', { id: 'progress', className: 'quiet', role: 'status' }),
    make('section', { className: 'overview' },
      make('div', { className: 'art' }, picture,
        make('button', { className: 'small', disabled: busy, onclick: chooseFile }, 'Choose a picture…'),
        navigator.clipboard?.read ? make('button', { className: 'small', disabled: busy, onclick: pasteButton }, 'Paste a picture') : null,
        make('p', { className: 'quiet hint' }, 'Or press Ctrl+V, or drop one on this page.'),
        coverSong ? make('button', { className: 'small', disabled: busy, onclick: () => run('Putting back the earlier art…', undoCovers) }, 'Undo cover.jpg') : null),
      make('div', { className: 'shared' },
        ...Object.entries(SHARED).map(([name, label]) => sharedField(name, label)), genreHints(),
        make('p', { className: 'quiet' }, count1 === page.songs.length ? 'These apply to every song below.' : `These apply to the ${count(count1, 'ticked song')}.`))),
    page.art ? artChoice() : '',
    lookupPanel(), // both are blank when there's nothing to show, because null would appear as a word
    make('div', { className: 'scroll' }, make('table', {},
      make('thead', {}, make('tr', {}, make('th', {}, allTick()), make('th', {}, 'Play'), ...Object.values(OWN).map(label => make('th', {}, label)), make('th', {}, 'File'))),
      make('tbody', {}, ...page.songs.map(songRow)))),
    make('datalist', { id: 'genres' }, ...genres.map(genre => make('option', { value: genre }))));
  refresh();
  showListening();
}

function allTick() {
  const able = page.songs.filter(song => song.fields);
  const tick = make('input', { type: 'checkbox', 'aria-label': 'Include all songs', checked: able.length > 0 && able.every(song => song.on), disabled: !able.length });
  tick.addEventListener('change', () => { for (const song of able) song.on = tick.checked; showPage(); });
  return tick;
}

/** MusicBrainz's genres are only offered, because Cacophony is arranged by the genres already in use. */
function genreHints() {
  if (!page.genres.length) return null;
  const known = new Map(songs.filter(song => song.genre).map(song => [song.genre.toLowerCase(), song.genre]));
  const names = page.genres.map(genre => known.get(genre.toLowerCase()) ?? genre.replace(/(^|[\s-])\p{L}/gu, letter => letter.toUpperCase()));
  return make('div', { className: 'row hints' }, make('span', { className: 'quiet' }, 'Suggested genres:'),
    ...names.map(name => make('button', { className: 'small', onclick: () => { for (const song of chosen()) setEdit(song, 'genre', name); refresh(); } }, name)));
}

// ---------------------------------------------------------------- looking things up

function lookupPanel() {
  const ticked = chosen();
  if (!ticked.length) return '';
  const one = ticked.length === 1;
  const kind = page.query?.kind ?? (one ? 'song' : 'album');
  const source = ticked[0];
  const guess = {
    kind,
    title: kind === 'song' ? value(source, 'title') || source.title : value(source, 'album') || source.album || '',
    artist: kind === 'song' ? value(source, 'artist') || source.artist || '' : value(source, 'albumArtist') || value(source, 'artist') || source.albumArtist || source.artist || '',
  };
  const query = page.query ?? guess;
  const title = make('input', { value: query.title, 'aria-label': kind === 'song' ? 'Song to find' : 'Album to find', placeholder: kind === 'song' ? 'Song' : 'Album' });
  const artist = make('input', { value: query.artist, 'aria-label': 'Artist to find', placeholder: 'Artist' });
  const search = () => run('Searching MusicBrainz… When it’s busy, this can take half a minute.', async () => {
    page.query = { kind, title: title.value.trim(), artist: artist.value.trim() };
    page.results = (await ask('search', page.query)).albums;
    // A song is often on many compilations too, so put the album it's already on first.
    const album = value(source, 'album') || source.album || '';
    if (kind === 'song') page.results.sort((a, b) => likeness(b.album, album) - likeness(a.album, album));
  });
  const enter = event => { if (event.key === 'Enter' && !busy) search(); };
  title.addEventListener('keydown', enter);
  artist.addEventListener('keydown', enter);
  const other = kind === 'song' ? 'album' : 'song';
  const swap = one || kind === 'song' ? make('button', { disabled: busy, onclick: () => {
    page.query = { kind: other, title: other === 'song' ? value(source, 'title') || source.title : value(source, 'album') || source.album || '', artist: artist.value };
    page.results = null;
    showPage();
  } }, `Look up the ${other} instead`) : null;

  const results = page.results && make('ul', { className: 'results' }, ...page.results.map(result => {
    const cover = make('img', { alt: '', loading: 'lazy', src: `https://coverartarchive.org/release/${encodeURIComponent(result.release)}/front-250` });
    cover.addEventListener('error', () => cover.replaceWith(make('span', { className: 'no-art quiet' }, 'No art')));
    const facts = [result.date, result.country, result.format, result.tracks && count(result.tracks, 'track'), result.note].filter(Boolean).join(' · ');
    return make('li', {}, cover,
      make('div', { className: 'about' }, make('strong', {}, result.album), make('span', {}, result.song ? `${result.artist} – ${result.song}` : result.artist), make('span', { className: 'quiet' }, facts)),
      make('div', { className: 'row' },
        make('button', { className: 'small', disabled: busy, onclick: () => run('Getting the details… When MusicBrainz is busy, this can take half a minute.', () => fillIn(result.release)) }, 'Fill in details'),
        make('button', { className: 'small', disabled: busy, onclick: () => showArt({ id: result.release }) }, 'Use this art')));
  }));

  return make('section', { className: 'lookup' }, make('h2', {}, kind === 'song' ? 'Look up this song' : 'Look up this album'),
    make('div', { className: 'row' }, title, artist, make('button', { disabled: busy, onclick: search }, 'Look up'), swap),
    results, page.results && !page.results.length ? make('p', { className: 'quiet' }, 'Nothing was found. Try fewer or different words.') : null);
}

async function fillIn(id) {
  const release = await ask('release', { release: id });
  const ticked = chosen();
  const matches = matchTracks(ticked.map(song => ({
    id: song.id, seconds: song.seconds, title: value(song, 'title') || song.title, track: value(song, 'track') || song.track, disc: value(song, 'disc') || song.disc,
  })), release.tracks);
  page.genres = release.genres;
  for (const song of ticked) {
    const track = matches.get(song.id);
    if (!track) continue;
    const found = { album: release.album, year: release.year, title: track.title, artist: track.artist, track: song.fields.track.includes('/') ? `${track.track}/${track.of}` : String(track.track) };
    // Left blank when it says nothing new, as many libraries do.
    if (song.fields.albumArtist || release.albumArtist !== track.artist) found.albumArtist = release.albumArtist;
    if (song.fields.disc || release.discs > 1) found.disc = song.fields.disc.includes('/') ? `${track.disc}/${release.discs}` : String(track.disc);
    for (const [name, text] of Object.entries(found)) if (text && parseInt(text, 10) !== 0) setEdit(song, name, text);
  }
  const missed = ticked.length - matches.size;
  toast(!matches.size ? 'None of the songs match that album, so nothing was filled in.'
    : `Filled in ${count(matches.size, 'song')}. Check the changes, then save.${missed ? ` ${count(missed, 'song')} didn’t match a track.` : ''}`);
}

/** Offers a picture, which is saved only when asked. */
function showArt(art) {
  page.art = art;
  showPage();
  document.querySelector('.choice').scrollIntoView({ block: 'center' });
}

/** The songs that a picture is for. An album without MP3s can still have a cover.jpg. */
function artSongs() {
  return page.songs.some(song => song.fields) ? chosen() : page.songs;
}

function artChoice() {
  const ticked = artSongs();
  if (!ticked.length) {
    return make('section', { className: 'choice' }, make('p', {}, 'Tick at least one song to use this picture.'));
  }
  const mixed = ticked.some(song => song.mixed);
  const inside = make('input', { type: 'checkbox', checked: mixed, disabled: mixed });
  const art = page.art;
  const picture = art.canvas ?? make('img', { alt: 'Chosen art', src: `https://coverartarchive.org/release/${encodeURIComponent(art.id)}/front-250` });
  const able = ticked.some(song => song.fields);
  return make('section', { className: 'choice' }, picture, make('div', {},
    make('h2', {}, 'Use this picture?'),
    make('p', {}, mixed
      ? 'A folder here holds several albums, so the picture will go inside each ticked MP3.'
      : 'The picture will be saved as cover.jpg beside the songs, for the whole folder.'),
    mixed || !able ? null : make('label', {}, inside, ' Also put it inside each ticked MP3. The files get bigger, so devices download them again.'),
    make('div', { className: 'row' },
      make('button', { className: 'primary', disabled: busy, onclick: () => { const embed = inside.checked; void run('Saving the art…', () => saveArt(art, !mixed, embed)); } }, 'Save this art'),
      make('button', { disabled: busy, onclick: () => { page.art = null; showPage(); } }, 'Cancel'))));
}

// ---------------------------------------------------------------- your own pictures

/** The same limit as the server's, so that nothing larger is sent. */
const ART_SIZE = 1200;

/** Opens a picture from the clipboard or a file, and shrinks it so that a photo needn't be sent whole. */
async function useFile(file) {
  if (!page || busy) return;
  const current = page;
  let bitmap;
  try { bitmap = await createImageBitmap(file); } catch {
    toast('That isn’t a picture this browser can open. Try a JPG or PNG.');
    return;
  }
  const scale = Math.min(1, ART_SIZE / Math.max(bitmap.width, bitmap.height));
  const canvas = make('canvas', { width: Math.max(1, Math.round(bitmap.width * scale)), height: Math.max(1, Math.round(bitmap.height * scale)), role: 'img', 'aria-label': 'Chosen art' });
  const context = canvas.getContext('2d');
  context.fillStyle = '#fff'; // behind transparent pictures
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.imageSmoothingQuality = 'high';
  context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  bitmap.close();
  if (page === current && !busy) showArt({ canvas });
}

function chooseFile() {
  const input = make('input', { type: 'file', accept: 'image/*', onchange: () => { if (input.files[0]) void useFile(input.files[0]); } });
  input.click();
}

/** For phones, and anyone who would rather not use the keyboard. The browser may ask permission. */
async function pasteButton() {
  try {
    for (const item of await navigator.clipboard.read()) {
      const type = item.types.find(name => name.startsWith('image/'));
      if (type) return await useFile(await item.getType(type));
    }
    toast('There is no picture on the clipboard. Copy the image itself, not its link.');
  } catch { toast('The browser didn’t allow that. Try Ctrl+V, or choose a file.'); }
}

const pictureIn = data => [...data?.files ?? []].find(file => file.type.startsWith('image/'));

document.addEventListener('paste', event => {
  const file = pictureIn(event.clipboardData);
  if (!page || !file) return;
  // Some programs copy text along with a picture of it. In a text box, the text is what's wanted.
  if (event.target.matches?.('input') && event.clipboardData.getData('text/plain')) return;
  event.preventDefault();
  void useFile(file);
});
// Without these, dropping a file would leave the editor and open it.
document.addEventListener('dragover', event => { if (!event.target.matches?.('input')) event.preventDefault(); });
document.addEventListener('drop', event => {
  const file = pictureIn(event.dataTransfer);
  if (!file && event.target.matches?.('input')) return; // dragged text
  event.preventDefault();
  if (!page) return;
  if (file) void useFile(file);
  else toast('That isn’t a picture file. From another website, copy the image and paste it here.');
});

// ---------------------------------------------------------------- saving

/** Runs one job at a time, and shows what went wrong if it fails. */
async function run(label, job) {
  if (busy) return;
  const current = page;
  busy = true;
  showPage();
  progress(label);
  try { await job(); } catch (error) { toast(error.message); }
  busy = false;
  if (page === current && page) showPage();
}

function progress(text) {
  const line = document.getElementById('progress');
  if (line) line.textContent = text;
}

/** Takes in the server's answer after a change. */
function accept(song, answer) {
  artVersion++;
  keepListening(song.id);
  const { song: listed, ...details } = answer;
  delete song.problem;
  Object.assign(song, listed, details);
  songs = songs.map(other => other.id === song.id ? listed : other);
}

async function saveAll() {
  await run('Saving…', async () => {
    const list = changed();
    const failures = [];
    let done = 0;
    for (const song of list) {
      progress(`Saving ${done + failures.length + 1} of ${list.length}…`);
      try {
        accept(song, await ask('save', { id: song.id, changes: song.edits }));
        song.edits = {};
        done++;
      } catch (error) { failures.push(`${song.file}: ${error.message}`); }
    }
    // Whether a folder holds several albums depends on all its songs.
    const mixed = new Map();
    for (const song of songs) mixed.set(song.folder, (mixed.get(song.folder) ?? new Set()).add(song.album ?? ''));
    for (const song of page.songs) song.mixed = mixed.get(song.folder).size > 1;
    toast(failures.length ? `Saved ${done} of ${list.length}. ${failures[0]}` : `Saved ${count(done, 'song')}. The player updates within a few minutes.`);
  });
}

async function undoSong(song) {
  accept(song, await ask('undo', { id: song.id }));
  song.edits = {};
  toast('Put back the tags from before the last save.');
}

/** One song from each folder, because a cover belongs to the folder. */
const oneFromEach = list => [...new Map(list.map(song => [song.folder, song])).values()];

async function saveArt(art, beside, inside) {
  const ticked = artSongs();
  const id = art.id ?? (await ask('upload', { image: art.canvas.toDataURL('image/jpeg', 0.92).split(',')[1] })).art;
  if (beside) {
    for (const song of oneFromEach(ticked)) {
      const answer = await ask('cover', { id: song.id, art: id });
      artVersion++;
      for (const other of page.songs) if (other.folder === song.folder) other.undoCover = answer.undoCover;
    }
  }
  if (inside) {
    let done = 0;
    for (const song of ticked) {
      progress(`Adding art to ${++done} of ${ticked.length}…`);
      accept(song, await ask('embed', { id: song.id, art: id }));
    }
  }
  page.art = null;
  toast('Saved the art. The player updates within a few minutes.');
}

async function undoCovers() {
  for (const song of oneFromEach(page.songs.filter(s => s.undoCover))) {
    const answer = await ask('undo-cover', { id: song.id });
    artVersion++;
    for (const other of page.songs) if (other.folder === song.folder) other.undoCover = answer.undoCover;
  }
  toast('Put back the earlier art.');
}

// ---------------------------------------------------------------- start

window.addEventListener('beforeunload', event => { if (busy || (page?.songs.length && changed().length)) event.preventDefault(); });
window.addEventListener('popstate', () => {
  if (!page) return;
  if (busy) { history.pushState({ editing: true }, ''); toast('Wait for this to finish first.'); return; }
  if (changed().length && !confirm('Leave without saving your changes?')) { history.pushState({ editing: true }, ''); return; }
  showList();
});

try {
  for (;;) {
    const answer = await ask('list');
    songs = answer.songs;
    if (!answer.left) break;
    view.replaceChildren(make('p', { className: 'quiet' }, `Reading your music for the first time: ${songs.length} of ${songs.length + answer.left} songs…`));
  }
  showList();
} catch (error) {
  view.replaceChildren(make('p', { className: 'problem' }, error.message));
}
