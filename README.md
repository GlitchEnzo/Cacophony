# Cacophony

A web music player that streams your library and stores songs on the device, so they aren't downloaded every time.

## Try it on this computer

```
npm install
npm run build
npm run preview
```

Open the address it prints. It plays the generated tones in `sample/`. For work on the code, `npm run dev` reloads as you edit, but only the built version opens offline.

If TypeScript reports that `lib.d.ts` is missing on Windows, the project's folder path is too long. Move it somewhere shorter.

## Put it on DreamHost

1. Give the site HTTPS in the DreamHost panel. Storing songs doesn't work without it.
2. Run `npm run build` and upload everything **inside** `dist/` to the site's folder. Include `.htaccess`, which some upload tools hide.
3. Create a folder named `library` beside `index.html` and upload your music into it. Any folder structure works.
4. Connect over SSH and run the scan:

   ```
   php ~/music.example.com/scan.php
   ```

   It needs PHP 8.1 or newer. It reads the tags and lengths from MP3, M4A, FLAC, Ogg and Opus files and writes `library.json`. It also puts small copies of the album art in a folder named `art`.
5. Run the scan again after adding, replacing or removing music, or add it as a cron job in the DreamHost panel. Opening `scan.php` in a browser is refused on purpose.

Songs without tags are named from `library/Genre/Artist/Album/01 - Title.mp3`.

### Music in other folders

Music that is already elsewhere on the same website can stay there. Name the folders when you scan, and they are used instead of `library`:

```
php ~/example.com/player/scan.php ~/example.com/media/music ~/example.com/downloads
```

Name every folder each time, in the cron job too, because each scan replaces the whole list. If one can't be opened, the scan stops and the player keeps its old list. Put quotes around a folder whose name has spaces.

Two things cover only the player's own folder: a password on it doesn't protect music elsewhere, and its `.htaccess` doesn't stop visitors listing the files in other folders. To stop that, put a file named `.htaccess` containing `Options -Indexes` in each music folder.

Without a password, anyone who finds the address can download the music. DreamHost can password-protect the whole site folder.

## Album art

The scan looks for art in this order:

1. An image beside the songs named `cover`, `folder`, `front`, `album` or `albumart` (JPG, PNG, WebP or GIF). It is skipped if the folder holds songs from several albums. For folders such as `Album/CD 1`, the image can be in `Album`.
2. The picture inside a song.

Albums with neither show their initials, and the scan lists them. To add or change a picture, put a `cover.jpg` in the album's folder and scan again.

Shrinking pictures needs PHP's GD extension. Without it, pictures keep their full size and any over 2 MB are skipped.

## Editing tags

The tag editor in `editor/` changes the tags and album art of MP3s on the server, and can look them up. It's a separate, password-protected website. [Its own guide](editor/README.md) explains how to set it up.

## How storing works

Every song stored on the device is either **cached** or **saved**. Both play offline and count towards the limit.

- A song is cached as you play it, and the next song in the queue is cached ahead of time. A song that isn't stored yet streams while a second download caches it, so its first play can use up to twice the data.
- "Save" stores a song and never removes it to make room. Clicking "Saved" turns it back into a cached song. Songs waiting to download are listed at the top of the Offline tab, where they can be cancelled. If the connection drops or the page is closed, they carry on when it's back.
- Stored songs stay under a limit, 2 GB unless you change it in Settings. The least recently played cached songs go first.
- If a file on the server changes size, the next scan makes the player drop its copy. Saved songs are downloaded again right away, cached ones the next time they play.
- Album art is stored apart from the songs, because an album shares one picture. It's stored when it's first shown, or along with one of the album's songs. It doesn't count towards the limit. "Remove all stored songs" clears it, and art the library no longer uses is removed automatically.

## Picking up where you left off

Opening the site again on the same device brings back the last page, the queue and the place in the song, paused until you press play. This is stored only in that browser. A link to a particular page opens that page instead.

## Songs from other places

"Add song" in Settings accepts a direct link to an audio file. It can be stored only if that server sends CORS headers. Otherwise it is marked "Stream only".

Added songs live in that one browser. Use Export and Import in Settings to move them.

## Where things are

| File | Purpose |
|---|---|
| `src/library.ts` | Reading, grouping and searching songs |
| `src/cache.ts`, `src/download.worker.ts` | Storing songs and staying under the limit |
| `src/art.ts` | Storing album art |
| `src/player.ts` | Queue, playback and media keys |
| `src/session.ts` | Remembering the page, queue and place in the song |
| `src/probe.ts` | Checking links before adding them |
| `src/main.ts` | The interface |
| `src/sw.js` | Opening the app offline |
| `public/scan.php` | The server's music scan |
| `public/tags.php` | Reading tags, for the scan and the tag editor |
| `editor/` | The tag editor, which isn't part of the player's build |
