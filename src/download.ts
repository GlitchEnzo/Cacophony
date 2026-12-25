/** Messages between the page and the download worker. */
export type DownloadRequest = { job: number; url: string; file: string; maxBytes: number } | { abort: number };
export type DownloadFailure = 'network' | 'not-audio' | 'too-big' | 'quota' | 'aborted';
export type DownloadResult =
  | { job: number; ok: true; size: number; type: string }
  | { job: number; ok: false; reason: DownloadFailure };
