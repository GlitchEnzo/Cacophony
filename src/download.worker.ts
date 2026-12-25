/**
 * Streams one song at a time from the network into the origin private file system.
 * It runs in a worker because createSyncAccessHandle, the write method with the widest
 * browser support, only exists there. The song is never held in memory whole.
 */
import type { DownloadFailure, DownloadRequest, DownloadResult } from './download';

declare const self: DedicatedWorkerGlobalScope;

class Failure extends Error { constructor(readonly reason: DownloadFailure) { super(reason); } }

const running = new Map<number, AbortController>();

self.onmessage = async (event: MessageEvent<DownloadRequest>) => {
  const request = event.data;
  if ('abort' in request) { running.get(request.abort)?.abort(); return; }

  const { job, url, file, maxBytes } = request;
  const controller = new AbortController();
  running.set(job, controller);
  let result: DownloadResult;
  try {
    result = { job, ok: true, ...await download(url, file, maxBytes, controller.signal) };
  } catch (error) {
    const name = error instanceof Error ? error.name : '';
    const reason = controller.signal.aborted ? 'aborted'
      : error instanceof Failure ? error.reason
      : name === 'QuotaExceededError' ? 'quota' : 'network';
    result = { job, ok: false, reason };
  }
  running.delete(job);
  self.postMessage(result);
};

async function download(url: string, file: string, maxBytes: number, signal: AbortSignal) {
  const response = await fetch(url, { signal });
  if (response.status !== 200 || !response.body) throw new Failure('network');
  const type = (response.headers.get('content-type') ?? '').split(';')[0]!.trim();
  if (type.startsWith('text/')) throw new Failure('not-audio');
  if (Number(response.headers.get('content-length')) > maxBytes) throw new Failure('too-big');

  const folder = await (await navigator.storage.getDirectory()).getDirectoryHandle('songs', { create: true });
  const handle = await (await folder.getFileHandle(file, { create: true })).createSyncAccessHandle();
  let size = 0;
  let complete = false;
  try {
    const reader = response.body.getReader();
    for (;;) {
      const { done, value } = await reader.read();
      if (done) break;
      if (size + value.byteLength > maxBytes) throw new Failure('too-big');
      // A full disk can show up as a short write rather than an exception.
      if (handle.write(value, { at: size }) !== value.byteLength) throw new Failure('quota');
      size += value.byteLength;
    }
    if (size === 0) throw new Failure('network');
    handle.flush();
    complete = true;
  } finally {
    handle.close();
    if (!complete) await folder.removeEntry(file).catch(() => {});
  }
  return { size, type };
}
