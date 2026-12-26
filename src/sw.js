/*
 * Lets the player itself open without a connection. The build fills in VERSION and FILES.
 * Album art is kept as it's seen. Music and library.json are left alone: the page stores those itself.
 */
const VERSION = '__VERSION__';
const FILES = '__FILES__';
const PREFIX = 'cacophony-app-';
const ART = 'cacophony-art'; // also in art.ts

self.addEventListener('install', event => {
  event.waitUntil((async () => {
    const cache = await caches.open(PREFIX + VERSION);
    await cache.addAll(FILES.map(file => new Request(file, { cache: 'reload' })));
    await self.skipWaiting();
  })());
});

self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    for (const name of await caches.keys()) {
      if (name.startsWith(PREFIX) && name !== PREFIX + VERSION) await caches.delete(name);
    }
    await self.clients.claim();
  })());
});

const artFolder = new URL('art/', self.registration.scope).href;

/** A picture's address changes when the picture does, so a stored copy is always right. */
async function art(request) {
  const cache = await caches.open(ART);
  const stored = await cache.match(request.url);
  if (stored) return stored;
  const response = await fetch(request);
  // Some servers answer with a web page when a file is missing.
  const isImage = response.headers.get('content-type')?.startsWith('image/');
  if (response.status === 200 && isImage) await cache.put(request.url, response.clone()).catch(() => {});
  return response;
}

const known = new Set(FILES.map(file => new URL(file, self.registration.scope).href));

self.addEventListener('fetch', event => {
  if (event.request.method !== 'GET') return;
  const url = new URL(event.request.url);
  if (url.href.startsWith(artFolder)) return event.respondWith(art(event.request));
  url.search = url.hash = '';
  if (!known.has(url.href)) return;
  event.respondWith((async () => {
    const cache = await caches.open(PREFIX + VERSION);
    return await cache.match(url.href) ?? fetch(event.request);
  })());
});
