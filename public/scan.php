<?php
/**
 * Scans your music and writes library.json for the player.
 *
 *   php scan.php                      scans the "library" folder beside this file
 *   php scan.php FOLDER [FOLDER ...]  scans these folders instead
 *
 * The folders must be part of the same website as this file. Name all of them every time, because
 * each scan replaces the whole list.
 *
 * Reads tags and lengths from MP3, M4A, FLAC, Ogg and Opus files. Anything missing is guessed from
 * names such as library/Genre/Artist/Album/01 - Title.mp3. Your music is never changed.
 *
 * Album art comes from an image such as cover.jpg beside the songs, or else from inside a song.
 * Small copies go in the "art" folder.
 */
declare(strict_types=1);

// Visitors must not be able to start a scan. Command line and cron have no request method.
if (isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(403);
    exit("Run this from the command line or a cron job.\n");
}
if (!function_exists('mb_convert_encoding')) {
    exit_with('This script needs the PHP mbstring extension.');
}
require __DIR__ . '/tags.php';
ini_set('memory_limit', '256M');

/** Album art is shrunk to fit a square with sides of this many pixels. */
const ART_SIZE = 500;
/** Without the GD extension pictures can't be shrunk, and larger ones are skipped. */
const LARGEST_COPY = 2 * 1024 * 1024;
main(array_slice($argv, 1));

/** @param string[] $folders */
function main(array $folders): void
{
    $output = __DIR__ . '/library.json';
    $songs = [];
    $paths = [];
    $guessed = 0;
    foreach (music_folders($folders) as $root => $address) {
        $before = count($songs);
        foreach (audio_files($root) as $path) {
            // One folder can be inside another.
            if (isset($paths[$path])) {
                continue;
            }
            $tags = [];
            try {
                $tags = read_tags($path);
            } catch (Throwable $e) {
                fwrite(STDERR, "Couldn't read the tags in $path: {$e->getMessage()}\n");
            }
            if (!isset($tags['title'])) {
                $guessed++;
            }
            $songs[] = describe($path, $address, substr($path, strlen($root) + 1), $tags);
            $paths[$path] = true;
        }
        if ($folders) {
            echo "$root: ", count($songs) - $before, " songs\n";
        }
    }
    $paths = array_map('strval', array_keys($paths));
    $report = add_art($songs, $paths);

    $json = json_encode(
        ['generated' => gmdate('c'), 'songs' => $songs],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
    );
    // Write to one side and swap, so visitors never load half a file.
    $temporary = $output . '.new';
    if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $output)) {
        exit_with("Couldn't write $output. Check the folder's permissions and free space.");
    }
    echo 'Wrote ', count($songs), " songs to $output\n";
    if ($guessed) {
        echo "$guessed had no title tag, so their details came from file and folder names.\n";
    }
    if ($report !== null) {
        // Only now, because visitors were still using the old library.json until the swap.
        remove_old_art($songs);
        echo $report;
    }
}

/**
 * The folders to scan, each with its web address relative to this file. A mistake in any of them
 * stops the scan, because going on would drop that folder's songs from the player.
 *
 * @param string[] $folders
 * @return array<string, string>
 */
function music_folders(array $folders): array
{
    if (!$folders) {
        $root = __DIR__ . '/library';
        if (!is_dir($root)) {
            exit_with("There is no folder at $root. Create it and put your music inside, or name the folders to scan:\n  php scan.php FOLDER [FOLDER ...]");
        }
        return [$root => 'library'];
    }
    $found = [];
    foreach ($folders as $folder) {
        $root = realpath($folder);
        if ($root === false || !is_dir($root) || !is_readable($root)) {
            exit_with("Couldn't open the folder $folder. Nothing was changed.");
        }
        $found[$root] = web_path(__DIR__, $root);
    }
    return $found;
}

/** The web address that leads from one folder to another, such as ../media/music. */
function web_path(string $from, string $to): string
{
    $from = explode('/', trim($from, '/'));
    $to = explode('/', trim($to, '/'));
    while ($from && $to && $from[0] === $to[0]) {
        array_shift($from);
        array_shift($to);
    }
    return implode('/', [...($from ? array_fill(0, count($from), '..') : ['.']), ...array_map('rawurlencode', $to)]);
}

function exit_with(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function describe(string $path, string $address, string $relative, array $tags): array
{
    $song = ['url' => "$address/" . implode('/', array_map('rawurlencode', explode('/', $relative)))];
    $song += name_song($relative, $tags);
    try {
        $seconds = song_length($path);
        if ($seconds > 0) {
            $song['seconds'] = max(1, (int) round($seconds));
        }
    } catch (Throwable) {
        // Damaged or unusual. The song is listed without a length.
    }
    $song['size'] = filesize($path);
    return $song;
}

// ------------------------------------------------------------------ album art

/** Gives every song of an album the same picture. Returns a summary, or null if art had to be left out. */
function add_art(array &$songs, array $paths): ?string
{
    $albums = [];
    $namesIn = [];
    foreach ($songs as $i => $song) {
        $name = $song['album'] ?? '';
        // Songs without an album have nothing in common, so each stands alone.
        $key = $name === '' ? "song $i" : ($song['albumArtist'] ?? $song['artist'] ?? '') . "\0" . $name;
        $albums[$key][] = $i;
        $namesIn[dirname($paths[$i])][$name] = true;
    }

    $total = 0;
    $without = [];
    foreach ($albums as $members) {
        $art = null;
        foreach (pictures(array_map(fn($i) => $paths[$i], $members), $namesIn) as $data) {
            try {
                $art = make_art($data);
            } catch (RuntimeException $e) {
                fwrite(STDERR, "Left out the album art: {$e->getMessage()}\n");
                foreach ($songs as &$song) {
                    unset($song['art']);
                }
                return null;
            }
            if ($art !== null) {
                break;
            }
        }
        $first = $songs[$members[0]];
        $total += isset($first['album']) ? 1 : 0;
        if ($art !== null) {
            foreach ($members as $i) {
                $songs[$i]['art'] = "art/$art";
            }
        } elseif (isset($first['album'])) {
            $without[] = ($first['albumArtist'] ?? $first['artist'] ?? 'Unknown artist') . ' - ' . $first['album'];
        }
    }

    $report = 'Found art for ' . ($total - count($without)) . " of $total albums.\n";
    if (!can_shrink()) {
        $report .= "PHP's GD extension is missing, so pictures keep their full size.\n";
    }
    if ($without) {
        $report .= "No art for:\n  " . implode("\n  ", array_slice($without, 0, 20)) . "\n";
        $report .= count($without) > 20 ? '  and ' . (count($without) - 20) . " more\n" : '';
    }
    return $report;
}

/** The pictures an album could use, best first. Each is read only if those before it didn't work. */
function pictures(array $paths, array $namesIn): Generator
{
    foreach (array_unique(array_map('dirname', $paths)) as $folder) {
        // An image in a folder of several albums could belong to any of them.
        if (count($namesIn[$folder]) > 1) {
            continue;
        }
        $image = folder_image($folder);
        // Album/CD 1 and Album/CD 2 often share the image in Album.
        if ($image === null && preg_match('/^(cd|dis[ck])[\s_-]*\d+$/i', basename($folder)) && !isset($namesIn[dirname($folder)])) {
            $image = folder_image(dirname($folder));
        }
        if ($image !== null && filesize($image) <= LARGEST_TAG) {
            yield (string) file_get_contents($image);
        }
    }
    foreach ($paths as $path) {
        $data = Picture::inside($path);
        if ($data !== null) {
            yield $data;
        }
    }
}

/**
 * Saves a small copy in the art folder and returns its name, or null if the picture can't be used.
 * The name depends on the picture, so a new picture gets a new address and a repeat scan has nothing to do.
 */
function make_art(string $data): ?string
{
    $folder = __DIR__ . '/art';
    $info = @getimagesizefromstring($data);
    $extension = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if ($extension === null) {
        return null;
    }
    $name = substr(sha1(ART_SIZE . $data), 0, 16) . '.' . (can_shrink() ? 'jpg' : $extension);
    if (is_file("$folder/$name")) {
        return $name;
    }
    if (can_shrink()) {
        $data = $info[0] * $info[1] <= MOST_PIXELS ? shrink($data, ART_SIZE) : null;
    } elseif (strlen($data) > LARGEST_COPY) {
        $data = null;
    }
    if ($data === null) {
        return null;
    }
    if (!is_dir($folder) && !@mkdir($folder, 0755)) {
        throw new RuntimeException("couldn't create the folder $folder");
    }
    if (@file_put_contents("$folder/$name.new", $data) !== strlen($data) || !rename("$folder/$name.new", "$folder/$name")) {
        throw new RuntimeException("couldn't write to the folder $folder");
    }
    return $name;
}

/** Deletes pictures made by earlier scans that no song uses now. Other files in the folder are left alone. */
function remove_old_art(array $songs): void
{
    $used = array_flip(array_column($songs, 'art'));
    foreach (is_dir(__DIR__ . '/art') ? scandir(__DIR__ . '/art') : [] as $name) {
        if (preg_match('/^[0-9a-f]{16}\.(jpg|png|gif|webp)$/', $name) && !isset($used["art/$name"])) {
            unlink(__DIR__ . "/art/$name");
        }
    }
}
