/*
 * Lets the player itself open without a connection. The build fills in VERSION and FILES.
 * Music and library.json are left alone: the page stores those itself.
 */
const VERSION = '__VERSION__';
const FILES = '__FILES__';
const PREFIX = 'cacophony-app-';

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

const known = new Set(FILES.map(file => new URL(file, self.registration.scope).href));

self.addEventListener('fetch', event => {
  if (event.request.method !== 'GET') return;
  const url = new URL(event.request.url);
  url.search = url.hash = '';
  if (!known.has(url.href)) return;
  event.respondWith((async () => {
    const cache = await caches.open(PREFIX + VERSION);
    return await cache.match(url.href) ?? fetch(event.request);
  })());
});
