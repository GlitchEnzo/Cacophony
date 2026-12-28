# Tag editor

Edits the ID3 tags and album art of the MP3s that Cacophony plays. It runs on DreamHost, on its own password-protected address. It needs PHP 8.1 or newer with the `mbstring`, `gd` and `curl` extensions.

## Before you start

If you had another tag editor on the server, delete it. Also look through that site for PHP files you don't recognise. If someone got in through the old one, they may have left a way back in, and it could reach this editor too.

## Set it up

In these steps, replace `USER` with your DreamHost user name, and `tags.example.com` and `music.example.com` with your own addresses.

1. **Update the player.** Run `npm run build` and upload `dist/` again. The editor needs the new `tags.php` beside `scan.php`.
2. **Make a new website** in the DreamHost panel, such as `tags.example.com`, under the same user as the music. Turn on HTTPS, and wait for the certificate before uploading anything, because a password can stop it from being issued. Use an address of its own, not a folder of another site, so that a weakness in that site can't use your login here.
3. **Upload the private part.** Put the folder `editor/cacophony-editor` in your home folder, *beside* the website's folder and not inside it:

   ```
   /home/USER/cacophony-editor/     the program, settings and password
   /home/USER/tags.example.com/     only what's in editor/web
   ```

4. **Fill in the settings.** Copy `config.example.php` to `config.php` in the same folder and change the values. List the same music folders that you use for the scan.
5. **Make the password** over SSH. Use a long random one from a password manager, because nothing limits how often someone can guess. The name must match `user` in `config.php`.

   ```
   htpasswd -cB ~/cacophony-editor/passwords me
   ```

6. **Set the permissions.** Apache has to read the password file, which holds only a scrambled form of the password. Nobody else needs the rest.

   ```
   chmod 711 ~/cacophony-editor
   chmod 644 ~/cacophony-editor/passwords
   chmod 600 ~/cacophony-editor/*.php
   ```

7. **Upload the public part.** Change `USER` in `editor/web/.htaccess`, then upload everything in `editor/web` to the website's folder. Some upload tools hide `.htaccess`.
8. **Check the lock before using it.** Both of these must be refused:

   ```
   curl -I https://tags.example.com/
   curl -I https://tags.example.com/editor.js
   ```

   Each should say `401`. If the first says `403`, Apache isn't asking for the password, so check that `.htaccess` was uploaded. If it says `500`, check the path in `.htaccess`. If the second says `200`, `.htaccess` isn't working. An `http://` address should give a redirect or `403`, and never ask for the password.
9. **Replace the scan's cron job** with this one, every 5 minutes. It scans only after an edit.

   ```
   php /home/USER/cacophony-editor/rescan.php
   ```

   If you had a scheduled scan to pick up new music, keep it, but change its command to the one above followed by `--always`. The folders then come from `config.php`.

Don't upload `editor/tests`.

## Use it

- Open an album or folder and type. Each change shows what was there before. Click that to put it back. Nothing is saved until you press "Save changes".
- The round button beside a song plays it, so you can check what it is. Drag the bar under the file name to skip ahead.
- The fields at the top apply to every ticked song. Untick songs to leave them out.
- "Look up" searches MusicBrainz. "Fill in details" matches your songs to that album's tracks by title, number and length. With one song ticked, it can search for that song instead of its album.
- Genres are only suggested, never filled in.
- "Use this art" saves `cover.jpg` in the album's folder. It can also go inside the MP3s, which is the only choice if the folder holds several albums.
- To use your own picture, open an album and press Ctrl+V, drop a file on the page, or press "Choose a picture…". You see it first, and nothing is saved until you press "Save this art". Copy the image itself, not a link to it.
- "Undo last save" puts a song's old tags back exactly. The five latest versions and the original are kept in `cacophony-editor/data/undo`.
- Only MP3s can be edited. Other formats are listed, but not changed.
- An MP3 with a damaged or very unusual tag is left alone, with a message saying why.

Small edits keep a file's size. If a file does change size, devices that stored the song download it again.

## How it stays safe

- Apache asks for the password before any PHP runs, and only over HTTPS. The program also refuses to start unless Apache confirms who you are, so a missing `.htaccess` locks it.
- The website's folder holds one short PHP file. Everything else is out of reach of a browser.
- The browser sends a song's id, never a file name. The program looks the id up in its own list, and it must be inside a music folder. Links are refused.
- It can change MP3 tags and album covers. It can't rename, run commands or delete, except for removing a `cover.jpg` that it added when you undo it.
- Every change needs a secret that only the editor's own page has, so other websites can't use your login.
- It downloads only from MusicBrainz and the Cover Art Archive, and nowhere else.
- Pictures are the only thing you can upload. The program draws each one again as a new JPEG, and the original is never stored, so nothing hidden in it reaches the server's folders.
- A changed song is written to one side, and its sound is compared with the original before it takes its place.

The password protects editing. It doesn't make the music private.

## Work on it

`editor/tests/run.php` tests the server part on copies of the sample music. `npm test` tests the matching.

```
php editor/tests/run.php
```

To try it on this computer, put a copy of `editor/cacophony-editor` and `editor/web` side by side in another folder with a `config.php`, then run this from the project. The router stands in for Apache's password check.

```
php -S localhost:8090 -t PATH/TO/COPY/web editor/tests/router.php
```
