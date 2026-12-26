import { createHash } from 'node:crypto';
import { createReadStream, readFileSync, statSync } from 'node:fs';
import type { IncomingMessage, ServerResponse } from 'node:http';
import { extname, join, resolve, sep } from 'node:path';
import { defineConfig, type Plugin } from 'vite';

/** Writes sw.js with the list of built files, so the app can open offline. */
function serviceWorker(): Plugin {
  return {
    name: 'service-worker',
    apply: 'build',
    generateBundle: {
      order: 'post',
      handler(_options, bundle) {
        const fixed = ['manifest.webmanifest', 'icon-192.png', 'icon-512.png'];
        const hash = createHash('sha256');
        for (const [name, item] of Object.entries(bundle)) hash.update(name).update(item.type === 'chunk' ? item.code : item.source);
        for (const name of fixed) hash.update(readFileSync(join('public', name)));
        const files = ['./', ...Object.keys(bundle), ...fixed];
        const source = readFileSync('src/sw.js', 'utf8')
          .replace("'__FILES__'", () => JSON.stringify(files))
          .replace('__VERSION__', hash.digest('hex').slice(0, 12));
        this.emitFile({ type: 'asset', fileName: 'sw.js', source });
      },
    },
  };
}

/** Serves sample/ as if it were the music on the real server. Never part of the build. */
function sampleMusic(): Plugin {
  const root = resolve('sample');
  const types: Record<string, string> = {
    '.json': 'application/json', '.mp3': 'audio/mpeg', '.flac': 'audio/flac', '.ogg': 'audio/ogg', '.wav': 'audio/wav', '.m4a': 'audio/mp4',
    '.jpg': 'image/jpeg',
  };
  const serve = (req: IncomingMessage, res: ServerResponse, next: () => void) => {
    const path = new URL(req.url ?? '/', 'http://localhost').pathname;
    if (path !== '/library.json' && !/^\/(library|art)\//.test(path)) return next();
    let file: string, size: number;
    try {
      file = join(root, decodeURIComponent(path));
      if (!file.startsWith(root + sep)) throw new Error('outside sample/');
      const info = statSync(file);
      if (!info.isFile()) throw new Error('not a file');
      size = info.size;
    } catch { res.statusCode = 404; return void res.end('Not found'); }
    res.setHeader('Content-Type', types[extname(file)] ?? 'application/octet-stream');
    res.setHeader('Accept-Ranges', 'bytes');
    const range = /^bytes=(\d+)-(\d*)$/.exec(req.headers.range ?? '');
    const from = range ? Number(range[1]) : 0;
    const until = range?.[2] ? Math.min(Number(range[2]), size - 1) : size - 1;
    if (range) {
      if (from > until) { res.statusCode = 416; return void res.end(); }
      res.statusCode = 206;
      res.setHeader('Content-Range', `bytes ${from}-${until}/${size}`);
    }
    res.setHeader('Content-Length', until - from + 1);
    createReadStream(file, { start: from, end: until }).pipe(res);
  };
  return {
    name: 'sample-music',
    configureServer(server) { server.middlewares.use(serve); },
    configurePreviewServer(server) { server.middlewares.use(serve); },
  };
}

export default defineConfig({
  base: './',
  plugins: [serviceWorker(), sampleMusic()],
});
