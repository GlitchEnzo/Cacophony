<?php
/** Finds the songs that may be edited, and keeps what undo needs. */
declare(strict_types=1);

/** How many earlier versions to keep for each song, besides the original. */
const UNDO_STEPS = 5;

final class Library
{
    private const FORMAT = 1;
    /** @var array<string, string> each folder's real path, by a short name for it */
    private array $roots = [];
    private ?array $index = null;

    /** @param string[] $folders */
    public function __construct(array $folders, private string $data)
    {
        foreach ($folders as $folder) {
            $root = realpath($folder);
            if ($root === false || !is_dir($root)) {
                throw new Problem("Couldn’t open the music folder $folder. Check config.php.");
            }
            $root = self::slashes($root);
            $this->roots[substr(sha1($root), 0, 8)] = $root;
        }
        foreach (['', '/undo', '/art'] as $name) {
            if (!is_dir($data . $name) && !mkdir($data . $name, 0700, true)) {
                throw new Problem('Couldn’t create the editor’s data folder.');
            }
        }
    }

    private static function slashes(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
    }

    /**
     * Every song. Reading them all can take longer than a web request may last, so this stops after a
     * while and says how many are left. Asking again carries on.
     *
     * @return array{songs: array, left: int}
     */
    public function songs(float $seconds): array
    {
        $until = microtime(true) + $seconds;
        $old = $this->index();
        $new = [];
        $seen = [];
        $left = 0;
        foreach ($this->roots as $key => $root) {
            foreach (audio_files($root) as $path) {
                // One folder can be inside another.
                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                $relative = substr($path, strlen($root) + 1);
                $id = self::id($key, $relative);
                $stamp = self::stamp($path);
                if (($old[$id]['stamp'] ?? null) === $stamp) {
                    $new[$id] = $old[$id];
                } elseif (microtime(true) < $until) {
                    $new[$id] = self::entry($key, $relative, $path);
                } else {
                    $left++;
                }
            }
        }
        if ($new !== $old) {
            $this->save_index($new);
        }
        $songs = [];
        foreach ($new as $id => $entry) {
            $songs[] = self::shown((string) $id, $entry);
        }
        return ['songs' => $songs, 'left' => $left];
    }

    private static function id(string $root, string $relative): string
    {
        return 's' . substr(hash('sha256', "$root/$relative"), 0, 20);
    }

    private static function stamp(string $path): string
    {
        clearstatcache(true, $path);
        return @filemtime($path) . '-' . @filesize($path);
    }

    private static function entry(string $root, string $relative, string $path): array
    {
        $tags = [];
        try {
            $tags = read_tags($path);
        } catch (Throwable) {
            // It's listed by its file name. Opening it explains what's wrong.
        }
        return ['root' => $root, 'path' => $relative, 'stamp' => self::stamp($path), 'song' => name_song($relative, $tags)];
    }

    private static function shown(string $id, array $entry): array
    {
        return ['id' => $id, 'folder' => $entry['root'] . '/' . dirname($entry['path']), 'file' => basename($entry['path']),
            'editable' => self::is_mp3($entry['path'])] + $entry['song'];
    }

    private static function is_mp3(string $path): bool
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'mp3';
    }

    private function index(): array
    {
        if ($this->index === null) {
            $saved = json_decode((string) @file_get_contents("$this->data/index.json"), true);
            $this->index = ($saved['format'] ?? 0) === self::FORMAT ? $saved['songs'] : [];
        }
        return $this->index;
    }

    private function save_index(array $index): void
    {
        $this->index = $index;
        write_whole("$this->data/index.json", json_encode(['format' => self::FORMAT, 'songs' => $index],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /** Reads a song again after it changes. */
    public function refresh(string $id): array
    {
        $index = $this->index();
        $entry = $index[$id];
        $index[$id] = self::entry($entry['root'], $entry['path'], $this->path($id));
        $this->save_index($index);
        return self::shown($id, $index[$id]);
    }

    /**
     * The only way from a browser's request to a file. The browser sends an id, never a path, and the
     * file must still be an ordinary one inside a music folder.
     */
    public function path(string $id, bool $toEdit = false): string
    {
        $entry = $this->index()[$id] ?? null;
        $root = $this->roots[$entry['root'] ?? ''] ?? null;
        if ($root === null) {
            throw new Problem('That song isn’t in the list any more. Reload the page.');
        }
        $path = $root . '/' . $entry['path'];
        $real = realpath($path);
        if ($real === false || is_link($path) || !is_file($path) || self::slashes($real) !== $path) {
            throw new Problem('That song has been moved, or is a link. Reload the page.');
        }
        if ($toEdit && !self::is_mp3($path)) {
            throw new Problem('Only MP3 files can be edited.');
        }
        return $path;
    }

    /** Whether the folder holds songs from several albums, in which case the scan ignores its cover.jpg. */
    public function is_mixed(string $id): bool
    {
        $entry = $this->index()[$id];
        $albums = [];
        foreach ($this->index() as $other) {
            if ($other['root'] === $entry['root'] && dirname($other['path']) === dirname($entry['path'])) {
                $albums[$other['song']['album'] ?? ''] = true;
            }
        }
        return count($albums) > 1;
    }

    // -------------------------------------------------------------- changing songs

    public function save(string $id, array $changes): void
    {
        $this->edit($id, fn(Id3 $tag) => $tag->change($changes));
    }

    public function embed(string $id, string $jpeg): void
    {
        $this->edit($id, fn(Id3 $tag) => $tag->set_cover($jpeg));
    }

    private function edit(string $id, callable $change): void
    {
        $path = $this->path($id, true);
        $tag = Id3::read($path);
        $length = $tag->length;
        $oldEnd = $tag->old;
        $change($tag);
        $start = $tag->bytes();
        $current = $length ? (string) file_get_contents($path, false, null, 0, $length) : '';
        if ($start === $current && $tag->old === $oldEnd) {
            return;
        }
        $undo = $this->keep_undo($id, $current . $oldEnd, ['start' => $length, 'end' => strlen($oldEnd)]);
        try {
            replace_tags($path, $length, strlen($oldEnd), $start, $tag->old);
        } catch (Throwable $e) {
            unlink($undo);
            throw $e;
        }
        $this->need_scan();
    }

    /** Puts back the tags from before the last change, byte for byte. */
    public function undo(string $id): void
    {
        $path = $this->path($id, true);
        [$file, $info, $data] = $this->last_undo($id) ?? throw new Problem('There is nothing to undo.');
        $tag = Id3::read($path);
        replace_tags($path, $tag->length, strlen($tag->old), substr($data, 0, $info['start']), substr($data, $info['start']));
        unlink($file);
        $this->need_scan();
    }

    public function can_undo(string $id): bool
    {
        return $this->undo_files($id) !== [];
    }

    // -------------------------------------------------------------- cover.jpg

    /** The image beside a song that the scan would use. */
    public function folder_cover(string $id): ?string
    {
        return $this->is_mixed($id) ? null : folder_image(dirname($this->path($id)));
    }

    /**
     * Where to look for the picture of this song's album, in the order the scan does: images beside
     * the songs, then inside each song.
     *
     * @return array{images: string[], songs: string[]}
     */
    public function picture_files(string $id): array
    {
        $this->path($id);
        $index = $this->index();
        $album = self::album_of($id, $index[$id]);
        $folders = [];
        $found = ['images' => [], 'songs' => []];
        foreach ($index as $other => $entry) {
            if (self::album_of((string) $other, $entry) !== $album) {
                continue;
            }
            try {
                $path = $this->path((string) $other);
            } catch (Problem) {
                continue; // moved since the list was made
            }
            $found['songs'][] = $path;
            $folder = dirname($path);
            if (isset($folders[$folder])) {
                continue;
            }
            $folders[$folder] = true;
            if ($this->is_mixed((string) $other)) {
                continue;
            }
            $image = folder_image($folder);
            // Album/CD 1 and Album/CD 2 often share the image in Album.
            if ($image === null && str_contains($entry['path'], '/') && preg_match('/^(cd|dis[ck])[\s_-]*\d+$/i', basename($folder))
                && !$this->has_songs($entry['root'], dirname($entry['path'], 2))) {
                $image = folder_image(dirname($folder));
            }
            if ($image !== null) {
                $found['images'][] = $image;
            }
        }
        return $found;
    }

    /** Songs without an album have nothing in common, so each stands alone. */
    private static function album_of(string $id, array $entry): string
    {
        $song = $entry['song'];
        return isset($song['album']) ? ($song['albumArtist'] ?? $song['artist'] ?? '') . "\0" . $song['album'] : $id;
    }

    private function has_songs(string $root, string $folder): bool
    {
        foreach ($this->index() as $entry) {
            if ($entry['root'] === $root && dirname($entry['path']) === $folder) {
                return true;
            }
        }
        return false;
    }

    /** Saves the album's picture beside this song. */
    public function save_cover(string $id, string $jpeg): void
    {
        $path = $this->cover_path($id);
        $old = is_file($path) ? file_get_contents($path) : '';
        if ($old === $jpeg) {
            return;
        }
        $undo = $this->keep_undo($this->cover_id($id), (string) $old,
            ['name' => basename($path), 'existed' => is_file($path), 'new' => sha1($jpeg)]);
        try {
            write_whole($path, $jpeg, 0644);
        } catch (Throwable $e) {
            unlink($undo);
            throw $e;
        }
        $this->need_scan();
    }

    /** Puts back the earlier picture. If there was none, removes the one the editor made. */
    public function undo_cover(string $id): void
    {
        [$file, $info, $data] = $this->last_undo($this->cover_id($id)) ?? throw new Problem('There is nothing to undo.');
        $path = dirname($this->path($id)) . '/' . $info['name'];
        if (!is_file($path) || is_link($path) || sha1_file($path) !== $info['new']) {
            throw new Problem('The picture has been changed since, so it was left alone.');
        }
        if ($info['existed']) {
            write_whole($path, $data, 0644);
        } elseif (!unlink($path)) {
            throw new Problem('Couldn’t remove the picture.');
        }
        unlink($file);
        $this->need_scan();
    }

    public function can_undo_cover(string $id): bool
    {
        return $this->undo_files($this->cover_id($id)) !== [];
    }

    private function cover_id(string $id): string
    {
        $entry = $this->index()[$id] ?? throw new Problem('That song isn’t in the list any more. Reload the page.');
        return 'c' . substr(hash('sha256', $entry['root'] . '/' . dirname($entry['path'])), 0, 20);
    }

    /** Usually cover.jpg, but an existing Cover.jpg would win over that in the scan, so it's replaced instead. */
    private function cover_path(string $id): string
    {
        $folder = dirname($this->path($id));
        $current = folder_image($folder);
        $path = "$folder/cover.jpg";
        if ($current !== null && strtolower(pathinfo($current, PATHINFO_FILENAME)) === 'cover' && strcmp(basename($current), 'cover.jpg') < 0) {
            if (!in_array(strtolower(pathinfo($current, PATHINFO_EXTENSION)), ['jpg', 'jpeg'], true)) {
                throw new Problem('The player would still use ' . basename($current) . ' in this folder. Remove that file first.');
            }
            $path = $current;
        }
        if (is_link($path)) {
            throw new Problem('The folder’s picture is a link, so it was left alone.');
        }
        return $path;
    }

    // -------------------------------------------------------------- undo files

    /** @return string[] oldest first */
    private function undo_files(string $id): array
    {
        $files = glob("$this->data/undo/$id-*") ?: [];
        sort($files);
        return $files;
    }

    private function keep_undo(string $id, string $data, array $info): string
    {
        $files = $this->undo_files($id);
        $last = $files ? (int) substr(end($files), -6) : 0;
        $file = sprintf('%s/undo/%s-%06d', $this->data, $id, $last + 1);
        write_whole($file, json_encode($info, JSON_THROW_ON_ERROR) . "\n" . $data);
        // The oldest is the original, so it always stays.
        foreach (array_slice($files, 1, max(0, count($files) - UNDO_STEPS)) as $extra) {
            unlink($extra);
        }
        return $file;
    }

    /** @return array{string, array, string}|null */
    private function last_undo(string $id): ?array
    {
        $files = $this->undo_files($id);
        if (!$files) {
            return null;
        }
        $file = end($files);
        [$info, $data] = explode("\n", (string) file_get_contents($file), 2);
        return [$file, json_decode($info, true, 512, JSON_THROW_ON_ERROR), $data];
    }

    /** Asks rescan.php to update the player the next time it runs. */
    private function need_scan(): void
    {
        touch("$this->data/rescan-needed");
    }
}

/** Writes to one side and swaps, so a full disk can't leave half a file. */
function write_whole(string $path, string $data, int $mode = 0600): void
{
    $temporary = dirname($path) . '/.tag-editor-' . bin2hex(random_bytes(8)) . '.tmp';
    $isWritten = @file_put_contents($temporary, $data) === strlen($data);
    if (!$isWritten || !chmod($temporary, $mode) || !rename($temporary, $path)) {
        @unlink($temporary);
        throw new Problem('Couldn’t write ' . basename($path) . '. Check the folder’s permissions and free space.');
    }
}
