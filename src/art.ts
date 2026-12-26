/**
 * Stores album art on the device, apart from the songs because a whole album shares one picture.
 * The service worker answers from the same place, and adds pictures as they're seen.
 */
const NAME = 'cacophony-art'; // also in sw.js

/** Pictures already checked, so each is looked up once per visit. */
const known = new Set<string>();

/** Only art made by scan.php is stored. Its names change with the picture, so copies never go out of date. */
const isOurs = (url: string): boolean => url.startsWith(new URL('art/', document.baseURI).href);

/** Makes sure these pictures are on the device. */
export async function storeArt(urls: Iterable<string | undefined>): Promise<void> {
  if (!('caches' in globalThis)) return;
  const wanted: string[] = [];
  for (const url of urls) {
    if (!url || known.has(url) || !isOurs(url)) continue;
    known.add(url);
    wanted.push(url);
  }
  if (!wanted.length) return;
  const store = await caches.open(NAME);
  for (const url of wanted) {
    try {
      if (await store.match(url)) continue;
      const response = await fetch(url);
      // Some servers answer with a web page when a file is missing.
      if (response.status === 200 && response.headers.get('content-type')?.startsWith('image/')) await store.put(url, response);
    } catch { known.delete(url); /* offline or full: try again later */ }
  }
}

/** Removes pictures the library no longer uses. */
export async function pruneArt(used: Set<string | undefined>): Promise<void> {
  if (!('caches' in globalThis)) return;
  const store = await caches.open(NAME);
  for (const { url } of await store.keys()) {
    if (used.has(url)) continue;
    known.delete(url);
    await store.delete(url);
  }
}

export async function clearArt(): Promise<void> {
  known.clear();
  if ('caches' in globalThis) await caches.delete(NAME);
}
