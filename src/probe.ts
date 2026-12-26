/** Works out what the browser can do with a link the user wants to add. */
export type LinkCheck = { ok: true; cacheable: boolean; seconds: number } | { ok: false; message: string };

export async function checkLink(url: string): Promise<LinkCheck> {
  if (location.protocol === 'https:' && new URL(url).protocol === 'http:') {
    return { ok: false, message: 'This link starts with http://. Browsers block those on a secure page, so try https:// instead.' };
  }
  const [response, seconds] = await Promise.all([readable(url), lengthIfPlayable(url)]);
  if (response?.type.startsWith('text/html')) {
    return { ok: false, message: 'This link opens a web page, not an audio file. Look for a direct download link.' };
  }
  if (response && !response.ok) return { ok: false, message: `The server answered with error ${response.status}.` };
  if (seconds === null) {
    return { ok: false, message: "The browser couldn't play anything at this link. Check that it opens an audio file directly." };
  }
  return { ok: true, cacheable: response !== null, seconds };
}

/** Null when CORS, or the network, stops this page from reading the response. */
async function readable(url: string): Promise<{ ok: boolean; status: number; type: string } | null> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 10_000);
  try {
    const r = await fetch(url, { signal: controller.signal });
    return { ok: r.ok, status: r.status, type: r.headers.get('content-type') ?? '' };
  } catch {
    return null;
  } finally {
    clearTimeout(timer);
    controller.abort(); // the headers are enough
  }
}

/** Null when the browser can't play it, and 0 when it can but doesn't know the length. */
function lengthIfPlayable(url: string): Promise<number | null> {
  return new Promise(resolve => {
    const audio = new Audio();
    const finish = (result: number | null) => {
      clearTimeout(timer);
      audio.onloadedmetadata = audio.onerror = null;
      audio.removeAttribute('src');
      audio.load();
      resolve(result);
    };
    const timer = setTimeout(() => finish(null), 10_000);
    audio.preload = 'metadata';
    audio.onloadedmetadata = () => finish(Number.isFinite(audio.duration) ? Math.round(audio.duration) : 0);
    audio.onerror = () => finish(null);
    audio.src = url;
  });
}
