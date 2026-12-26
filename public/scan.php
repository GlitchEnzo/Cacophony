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
ini_set('memory_limit', '256M');

const EXTENSIONS = ['mp3', 'm4a', 'flac', 'ogg', 'opus', 'wav'];
/** Tags, including artwork, larger than this are skipped. */
const LARGEST_TAG = 32 * 1024 * 1024;
/** Album art is shrunk to fit a square with sides of this many pixels. */
const ART_SIZE = 500;
/** Names for an image beside the songs, best first. */
const ART_NAMES = ['cover', 'folder', 'front', 'album', 'albumart'];
/** Opening a picture takes several bytes for every pixel, so a larger one could run out of memory. */
const MOST_PIXELS = 30_000_000;
/** Without the GD extension pictures can't be shrunk, and larger ones are skipped. */
const LARGEST_COPY = 2 * 1024 * 1024;
const GENRES = [
    'Blues', 'Classic Rock', 'Country', 'Dance', 'Disco', 'Funk', 'Grunge', 'Hip-Hop',
    'Jazz', 'Metal', 'New Age', 'Oldies', 'Other', 'Pop', 'R&B', 'Rap',
    'Reggae', 'Rock', 'Techno', 'Industrial', 'Alternative', 'Ska', 'Death Metal', 'Pranks',
    'Soundtrack', 'Euro-Techno', 'Ambient', 'Trip-Hop', 'Vocal', 'Jazz+Funk', 'Fusion', 'Trance',
    'Classical', 'Instrumental', 'Acid', 'House', 'Game', 'Sound Clip', 'Gospel', 'Noise',
    'Alt. Rock', 'Bass', 'Soul', 'Punk', 'Space', 'Meditative', 'Instrumental Pop', 'Instrumental Rock',
    'Ethnic', 'Gothic', 'Darkwave', 'Techno-Industrial', 'Electronic', 'Pop-Folk', 'Eurodance', 'Dream',
    'Southern Rock', 'Comedy', 'Cult', 'Gangsta Rap', 'Top 40', 'Christian Rap', 'Pop/Funk', 'Jungle',
    'Native American', 'Cabaret', 'New Wave', 'Psychedelic', 'Rave', 'Showtunes', 'Trailer', 'Lo-Fi',
    'Tribal', 'Acid Punk', 'Acid Jazz', 'Polka', 'Retro', 'Musical', 'Rock & Roll', 'Hard Rock',
    'Folk', 'Folk-Rock', 'National Folk', 'Swing', 'Fast-Fusion', 'Bebop', 'Latin', 'Revival',
    'Celtic', 'Bluegrass', 'Avantgarde', 'Gothic Rock', 'Progressive Rock', 'Psychedelic Rock', 'Symphonic Rock', 'Slow Rock',
    'Big Band', 'Chorus', 'Easy Listening', 'Acoustic', 'Humour', 'Speech', 'Chanson', 'Opera',
    'Chamber Music', 'Sonata', 'Symphony', 'Booty Bass', 'Primus', 'Porn Groove', 'Satire', 'Slow Jam',
    'Club', 'Tango', 'Samba', 'Folklore', 'Ballad', 'Power Ballad', 'Rhythmic Soul', 'Freestyle',
    'Duet', 'Punk Rock', 'Drum Solo', 'A Cappella', 'Euro-House', 'Dance Hall', 'Goa', 'Drum & Bass',
    'Club-House', 'Hardcore', 'Terror', 'Indie', 'BritPop', 'Afro-Punk', 'Polsk Punk', 'Beat',
    'Christian Gangsta Rap', 'Heavy Metal', 'Black Metal', 'Crossover', 'Contemporary Christian', 'Christian Rock', 'Merengue', 'Salsa',
    'Thrash Metal', 'Anime', 'JPop', 'Synthpop', 'Abstract', 'Art Rock', 'Baroque', 'Bhangra',
    'Big Beat', 'Breakbeat', 'Chillout', 'Downtempo', 'Dub', 'EBM', 'Eclectic', 'Electro',
    'Electroclash', 'Emo', 'Experimental', 'Garage', 'Global', 'IDM', 'Illbient', 'Industro-Goth',
    'Jam Band', 'Krautrock', 'Leftfield', 'Lounge', 'Math Rock', 'New Romantic', 'Nu-Breakz', 'Post-Punk',
    'Post-Rock', 'Psytrance', 'Shoegaze', 'Space Rock', 'Trop Rock', 'World Music', 'Neoclassical', 'Audiobook',
    'Audio Theatre', 'Neue Deutsche Welle', 'Podcast', 'Indie Rock', 'G-Funk', 'Dubstep', 'Garage Rock', 'Psybient',
];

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

/** @return string[] */
function audio_files(string $folder): array
{
    $found = [];
    $names = scandir($folder);
    if ($names === false) {
        fwrite(STDERR, "Couldn't open $folder\n");
        return [];
    }
    foreach ($names as $name) {
        if ($name[0] === '.') {
            continue;
        }
        $path = "$folder/$name";
        if (is_dir($path)) {
            // Following links could loop forever or publish files from elsewhere.
            if (!is_link($path)) {
                array_push($found, ...audio_files($path));
            }
        } elseif (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), EXTENSIONS, true)) {
            $found[] = $path;
        }
    }
    return $found;
}

function describe(string $path, string $address, string $relative, array $tags): array
{
    $folders = explode('/', $relative);
    $name = preg_replace('/\.[^.]+$/', '', array_pop($folders));
    $name = trim(str_replace('_', ' ', $name));
    $guess = ['album' => array_pop($folders), 'artist' => array_pop($folders), 'genre' => array_pop($folders)];
    if (preg_match('/^(\d{1,3})(?:\s*[-.]\s*|\s+)(\S.*)$/', $name, $m)) {
        $guess['track'] = (int) $m[1];
        $name = $m[2];
    }
    if (str_contains($name, ' - ')) {
        [$artist, $name] = explode(' - ', $name, 2);
        $guess['artist'] ??= $artist;
    }
    $guess['title'] = $name;

    $song = ['url' => "$address/" . implode('/', array_map('rawurlencode', explode('/', $relative)))];
    foreach (['title', 'artist', 'albumArtist', 'album', 'genre', 'disc', 'track'] as $key) {
        $value = $tags[$key] ?? $guess[$key] ?? null;
        if ($value !== null && $value !== '' && $value !== 0) {
            $song[$key] = $value;
        }
    }
    if (!isset($song['albumArtist']) && !empty($tags['compilation'])) {
        $song['albumArtist'] = 'Various Artists';
    }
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

// ------------------------------------------------------------------ lengths

/** The song's length in seconds, or 0 if it can't be told. */
function song_length(string $path): float
{
    $file = fopen($path, 'rb');
    if ($file === false) {
        return 0;
    }
    try {
        $size = fstat($file)['size'];
        $start = (string) fread($file, 12);
        $audio = 0;
        if (str_starts_with($start, 'ID3') && strlen($start) >= 10) {
            $audio = 10 + syncsafe(substr($start, 6, 4)) + (ord($start[5]) & 0x10 ? 10 : 0);
            fseek($file, $audio);
            $start = (string) fread($file, 12);
        }
        return match (true) {
            str_starts_with($start, 'fLaC') => flac_length($file, $audio + 4),
            str_starts_with($start, 'OggS') => ogg_length($file, $audio, $size),
            substr($start, 4, 4) === 'ftyp' => mp4_length($file, 0, $size),
            str_starts_with($start, 'RIFF') && substr($start, 8) === 'WAVE' => wav_length($file, $audio + 12, $size),
            default => mp3_length($file, $audio, $size),
        };
    } finally {
        fclose($file);
    }
}

function flac_length($file, int $at): float
{
    fseek($file, $at + 4);
    $info = take($file, 18);
    $rate = big_endian(substr($info, 10, 3)) >> 4;
    $samples = ((ord($info[13]) & 0x0F) << 32) | big_endian(substr($info, 14, 4));
    return $rate ? $samples / $rate : 0;
}

/** The last page of an Ogg stream says how many samples came before its end. */
function ogg_length($file, int $at, int $size): float
{
    fseek($file, $at);
    $page = (string) fread($file, 512);
    if (strlen($page) < 46) {
        return 0;
    }
    $serial = substr($page, 14, 4);
    $packet = substr($page, 27 + ord($page[26]));
    if (str_starts_with($packet, "\x01vorbis")) {
        $rate = unpack('V', $packet, 12)[1];
        $skip = 0;
    } elseif (str_starts_with($packet, 'OpusHead')) {
        $rate = 48000; // whatever the original was
        $skip = unpack('v', $packet, 10)[1];
    } else {
        return 0;
    }
    // A page is at most 65,307 bytes, so this much always holds a whole one.
    $tail = min(2 * 65307, $size - $at);
    fseek($file, $size - $tail);
    $data = take($file, $tail);
    while (($found = strrpos($data, 'OggS')) !== false) {
        if (strlen($data) >= $found + 18 && substr($data, $found + 14, 4) === $serial) {
            $samples = unpack('P', $data, $found + 6)[1];
            if ($samples >= 0) { // -1 means that no packet ends on this page
                return $rate ? max(0, $samples - $skip) / $rate : 0;
            }
        }
        $data = substr($data, 0, $found);
    }
    return 0;
}

function mp4_length($file, int $from, int $until): float
{
    foreach (mp4_boxes($file, $from, $until) as [$type, $body, $end]) {
        if ($type === 'moov') {
            return mp4_length($file, $body, $end);
        }
        if ($type === 'mvhd') {
            fseek($file, $body);
            $info = take($file, 32);
            $long = ord($info[0]) === 1; // 64-bit dates and length
            $scale = big_endian(substr($info, $long ? 20 : 12, 4));
            $length = big_endian(substr($info, $long ? 24 : 16, $long ? 8 : 4));
            return $scale && $length !== 0xFFFFFFFF ? max(0, $length) / $scale : 0;
        }
    }
    return 0;
}

function wav_length($file, int $at, int $size): float
{
    $perSecond = 0;
    while ($at + 8 <= $size) {
        fseek($file, $at);
        $header = take($file, 8);
        $length = unpack('V', $header, 4)[1];
        if (str_starts_with($header, 'fmt ')) {
            $perSecond = unpack('V', take($file, 12), 8)[1];
        } elseif (str_starts_with($header, 'data')) {
            return $perSecond ? min($length, $size - $at - 8) / $perSecond : 0;
        }
        $at += 8 + $length + $length % 2;
    }
    return 0;
}

/**
 * Most variable-rate files say how many frames they hold. For the rest, the size gives the length if
 * the bit rate is the same throughout, and otherwise every frame has to be counted.
 */
function mp3_length($file, int $from, int $size): float
{
    fseek($file, max($from, $size - 128));
    $until = $size - (fread($file, 3) === 'TAG' ? 128 : 0);
    $first = mp3_find_frame($file, $from, $until);
    if ($first === null) {
        return 0;
    }
    fseek($file, $first['at']);
    $data = (string) fread($file, 200);
    $xing = $first['xing'];
    if (in_array(substr($data, $xing, 4), ['Xing', 'Info'], true) && ord($data[$xing + 7]) & 1) {
        $frames = big_endian(substr($data, $xing + 8, 4));
    } elseif (substr($data, 36, 4) === 'VBRI') {
        $frames = big_endian(substr($data, 50, 4));
    }
    if (!empty($frames)) {
        return $frames * $first['samples'] / $first['rate'];
    }

    $same = true;
    for ($part = 1; $part < 16 && $same; $part++) {
        $sample = mp3_find_frame($file, $first['at'] + intdiv(($until - $first['at']) * $part, 16), $until);
        $same = $sample === null || $sample['bits'] === $first['bits'];
    }
    if ($same) {
        return ($until - $first['at']) * 8 / $first['bits'];
    }
    $seconds = 0;
    $at = $first['at'];
    while ($at + 4 <= $until) {
        fseek($file, $at);
        $frame = mp3_frame((string) fread($file, 4));
        if ($frame === null) {
            break;
        }
        $seconds += $frame['samples'] / $frame['rate'];
        $at += $frame['length'];
    }
    return $seconds;
}

/** The first frame from here on. Two more must follow it, because music can look like a frame by chance. */
function mp3_find_frame($file, int $from, int $until): ?array
{
    fseek($file, $from);
    $data = (string) fread($file, max(1, min(65536, $until - $from)));
    for ($i = 0; ($i = strpos($data, "\xFF", $i)) !== false; $i++) {
        $frame = mp3_frame(substr($data, $i, 4));
        $second = $frame ? mp3_frame(substr($data, $i + $frame['length'], 4)) : null;
        $third = $second ? mp3_frame(substr($data, $i + $frame['length'] + $second['length'], 4)) : null;
        if ($third && $second['rate'] === $frame['rate'] && $third['rate'] === $frame['rate']) {
            return ['at' => $from + $i] + $frame;
        }
    }
    return null;
}

/** Reads a frame's four-byte header, or returns null if it isn't one. */
function mp3_frame(string $header): ?array
{
    static $rates = [44100, 48000, 32000];
    static $kilobits = [
        'V1L1' => [0, 32, 64, 96, 128, 160, 192, 224, 256, 288, 320, 352, 384, 416, 448],
        'V1L2' => [0, 32, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384],
        'V1L3' => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320],
        'V2L1' => [0, 32, 48, 56, 64, 80, 96, 112, 128, 144, 160, 176, 192, 224, 256],
        'V2L2' => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
        'V2L3' => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
    ];
    if (strlen($header) < 4) {
        return null;
    }
    $bits = big_endian($header);
    $version = $bits >> 19 & 3; // 3 is MPEG 1, 2 is MPEG 2, 0 is MPEG 2.5
    $layer = 4 - ($bits >> 17 & 3);
    $rateIndex = $bits >> 10 & 3;
    if ($bits >> 21 !== 0x7FF || $version === 1 || $layer === 4 || $rateIndex === 3) {
        return null;
    }
    $isV1 = $version === 3;
    $rate = $rates[$rateIndex] >> [3 => 0, 2 => 1, 0 => 2][$version];
    $bitRate = 1000 * ($kilobits[($isV1 ? 'V1L' : 'V2L') . $layer][$bits >> 12 & 15] ?? 0);
    if ($bitRate === 0) {
        return null;
    }
    $samples = $layer === 1 ? 384 : ($layer === 3 && !$isV1 ? 576 : 1152);
    $padding = $bits >> 9 & 1;
    $isMono = ($bits >> 6 & 3) === 3;
    return [
        'length' => $layer === 1
            ? 4 * (intdiv(12 * $bitRate, $rate) + $padding)
            : intdiv(intdiv($samples, 8) * $bitRate, $rate) + $padding,
        'samples' => $samples,
        'rate' => $rate,
        'bits' => $bitRate,
        'xing' => 4 + ($isV1 ? ($isMono ? 17 : 32) : ($isMono ? 9 : 17)),
    ];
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

function folder_image(string $folder): ?string
{
    $best = null;
    $bestRank = count(ART_NAMES);
    foreach (scandir($folder) ?: [] as $name) {
        $rank = array_search(strtolower(pathinfo($name, PATHINFO_FILENAME)), ART_NAMES, true);
        $isImage = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
        if ($rank !== false && $rank < $bestRank && $isImage && is_file("$folder/$name")) {
            $best = "$folder/$name";
            $bestRank = $rank;
        }
    }
    return $best;
}

function can_shrink(): bool
{
    return function_exists('imagecreatefromstring') && function_exists('imagejpeg');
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
        $data = $info[0] * $info[1] <= MOST_PIXELS ? shrink($data) : null;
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

function shrink(string $data): ?string
{
    $from = @imagecreatefromstring($data);
    if ($from === false) {
        return null;
    }
    $width = imagesx($from);
    $height = imagesy($from);
    $scale = min(1, ART_SIZE / max($width, $height));
    $newWidth = max(1, (int) round($width * $scale));
    $newHeight = max(1, (int) round($height * $scale));
    $to = imagecreatetruecolor($newWidth, $newHeight);
    imagefill($to, 0, 0, imagecolorallocate($to, 255, 255, 255)); // behind transparent pictures
    imagecopyresampled($to, $from, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
    ob_start();
    imagejpeg($to, null, 82);
    return ob_get_clean() ?: null;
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

/** Catches the picture inside a music file as its tags are read, preferring the front cover. */
final class Picture
{
    /** Off while only the text is needed, so pictures are skipped rather than loaded. */
    public static bool $wanted = false;
    private static ?string $data = null;
    private static bool $isFront = false;

    public static function inside(string $path): ?string
    {
        self::$wanted = true;
        self::$data = null;
        self::$isFront = false;
        try {
            read_tags($path);
        } catch (Throwable) {
            // Already reported when the text was read.
        }
        self::$wanted = false;
        return self::$data;
    }

    public static function offer(string $data, int $kind): void
    {
        $isFront = $kind === 3;
        if ($data !== '' && (self::$data === null || ($isFront && !self::$isFront))) {
            self::$data = $data;
            self::$isFront = $isFront;
        }
    }

    /** An ID3 frame: text encoding, format, kind, description, then the picture. */
    public static function from_id3(string $data, int $version): void
    {
        $at = $version === 2 ? 4 : strpos($data, "\0", 1);
        if ($at === false || strlen($data) < $at + 4) {
            return;
        }
        $at += $version === 2 ? 0 : 1;
        $kind = ord($data[$at++]);
        if (in_array(ord($data[0]), [1, 2], true)) {
            // Two bytes a letter, so the end is a pair of zeros.
            while (substr($data, $at, 2) !== "\0\0") {
                $at += 2;
                if ($at >= strlen($data)) {
                    return;
                }
            }
            $at += 2;
        } else {
            $end = strpos($data, "\0", $at);
            if ($end === false) {
                return;
            }
            $at = $end + 1;
        }
        self::offer(substr($data, $at), $kind);
    }

    /** A FLAC picture block, which Ogg and Opus files use too. */
    public static function from_flac(string $data): void
    {
        $at = 0;
        $number = function () use ($data, &$at): int {
            $n = $at + 4 <= strlen($data) ? big_endian(substr($data, $at, 4)) : 0;
            $at += 4;
            return $n;
        };
        $kind = $number();
        $at += $number(); // format
        $at += $number(); // description
        $at += 16; // width, height, depth and colours
        $length = $number();
        self::offer(substr($data, $at, $length), $kind);
    }
}

// ------------------------------------------------------------------ tags

function read_tags(string $path): array
{
    $file = fopen($path, 'rb');
    if ($file === false) {
        throw new RuntimeException('the file could not be opened');
    }
    try {
        $start = (string) fread($file, 12);
        if (str_starts_with($start, 'ID3')) {
            $end = 10 + syncsafe(substr($start, 6, 4));
            fseek($file, $end);
            // Some tools put an ID3 tag in front of FLAC data.
            if (fread($file, 4) === 'fLaC') {
                return clean(flac_tags($file));
            }
            return clean(id3v2_tags($file, $start) + id3v1_tags($file));
        }
        if (str_starts_with($start, 'fLaC')) {
            fseek($file, 4);
            return clean(flac_tags($file));
        }
        if (str_starts_with($start, 'OggS')) {
            return clean(ogg_tags($file));
        }
        if (substr($start, 4, 4) === 'ftyp') {
            return clean(mp4_tags($file, 0, fstat($file)['size']));
        }
        return clean(id3v1_tags($file));
    } finally {
        fclose($file);
    }
}

/** Trims text, turns "3/12" into 3 and genre numbers into names, and drops blanks. */
function clean(array $tags): array
{
    $result = [];
    foreach ($tags as $key => $value) {
        if (in_array($key, ['track', 'disc', 'compilation'], true)) {
            $value = (int) $value;
        } else {
            $value = trim(mb_scrub((string) $value, 'UTF-8'), " \t\r\n\0");
            if ($key === 'genre' && preg_match('/^\(?(\d{1,3})\)?$/', $value, $m)) {
                $value = GENRES[(int) $m[1]] ?? '';
            } elseif ($key === 'genre') {
                $value = preg_replace('/^(\(\d+\))+(?=.)/', '', $value);
            }
        }
        if ($value) {
            $result[$key] = $value;
        }
    }
    return $result;
}

function syncsafe(string $bytes): int
{
    $n = 0;
    foreach (str_split($bytes) as $byte) {
        $n = ($n << 7) | (ord($byte) & 0x7F);
    }
    return $n;
}

function big_endian(string $bytes): int
{
    $n = 0;
    foreach (str_split($bytes) as $byte) {
        $n = ($n << 8) | ord($byte);
    }
    return $n;
}

/** Reads exactly this many bytes, or fails. */
function take($file, int $length): string
{
    if ($length === 0) {
        return '';
    }
    if ($length < 0 || $length > LARGEST_TAG) {
        throw new RuntimeException('a tag has an impossible size');
    }
    $data = stream_get_contents($file, $length);
    if ($data === false || strlen($data) !== $length) {
        throw new RuntimeException('the file ends too early');
    }
    return $data;
}

function id3v2_tags($file, string $header): array
{
    static $names = [
        'TIT2' => 'title', 'TPE1' => 'artist', 'TPE2' => 'albumArtist', 'TALB' => 'album',
        'TCON' => 'genre', 'TRCK' => 'track', 'TPOS' => 'disc', 'TCMP' => 'compilation',
        'TT2' => 'title', 'TP1' => 'artist', 'TP2' => 'albumArtist', 'TAL' => 'album',
        'TCO' => 'genre', 'TRK' => 'track', 'TPA' => 'disc', 'TCP' => 'compilation',
    ];
    $version = ord($header[3]);
    $flags = ord($header[5]);
    $size = syncsafe(substr($header, 6, 4));
    if ($version < 2 || $version > 4) {
        return [];
    }
    fseek($file, 10);
    $position = 0;
    $own = false;
    if (($flags & 0x80) && $version < 4) {
        // "Unsynchronised": a zero follows every 0xFF, and must go before anything is measured.
        $data = str_replace("\xFF\x00", "\xFF", take($file, $size));
        $size = strlen($data);
        $file = fopen('php://memory', 'w+b');
        $own = true;
        fwrite($file, $data);
        rewind($file);
    }
    if (($flags & 0x40) && $version > 2) {
        $extra = take($file, 4);
        $skip = $version === 4 ? syncsafe($extra) - 4 : big_endian($extra);
        fseek($file, $skip, SEEK_CUR);
        $position = 4 + $skip;
    }

    $tags = [];
    $head = $version === 2 ? 6 : 10;
    while ($position + $head <= $size) {
        $frame = take($file, $head);
        if ($frame[0] === "\0") {
            break; // padding
        }
        if ($version === 2) {
            $id = substr($frame, 0, 3);
            $length = big_endian(substr($frame, 3, 3));
            $frameFlags = 0;
        } else {
            $id = substr($frame, 0, 4);
            $length = $version === 4 ? syncsafe(substr($frame, 4, 4)) : big_endian(substr($frame, 4, 4));
            $frameFlags = ord($frame[9]);
        }
        $position += $head + $length;
        if ($length < 0 || $position > $size) {
            break;
        }
        $key = $names[$id] ?? null;
        $unreadable = $version === 4 ? $frameFlags & 0x0C : $frameFlags & 0xC0; // compressed or encrypted
        $picture = Picture::$wanted && ($id === 'APIC' || $id === 'PIC');
        if ($unreadable || ($key === null ? !$picture : isset($tags[$key]))) {
            fseek($file, $length, SEEK_CUR);
            continue;
        }
        $data = take($file, $length);
        if ($version === 4) {
            $prefix = ($frameFlags & 0x40 ? 1 : 0) + ($frameFlags & 0x01 ? 4 : 0);
            $data = substr($data, $prefix);
            if ($frameFlags & 0x02) {
                $data = str_replace("\xFF\x00", "\xFF", $data);
            }
        } elseif ($frameFlags & 0x20) {
            $data = substr($data, 1);
        }
        if ($picture) {
            Picture::from_id3($data, $version);
        } else {
            $tags[$key] = id3_text($data);
        }
    }
    if ($own) {
        fclose($file);
    }
    return array_filter($tags, fn($v) => $v !== '');
}

function id3_text(string $data): string
{
    if ($data === '') {
        return '';
    }
    $text = substr($data, 1);
    $text = match (ord($data[0])) {
        1 => str_starts_with($text, "\xFE\xFF")
            ? mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE')
            : mb_convert_encoding(str_starts_with($text, "\xFF\xFE") ? substr($text, 2) : $text, 'UTF-8', 'UTF-16LE'),
        2 => mb_convert_encoding($text, 'UTF-8', 'UTF-16BE'),
        3 => $text,
        default => mb_convert_encoding($text, 'UTF-8', 'Windows-1252'),
    };
    return trim(explode("\0", $text)[0]); // the first of several values
}

function id3v1_tags($file): array
{
    if (fseek($file, -128, SEEK_END) !== 0 || fread($file, 3) !== 'TAG') {
        return [];
    }
    $data = take($file, 125);
    $text = fn(int $at) => mb_convert_encoding(explode("\0", substr($data, $at, 30))[0], 'UTF-8', 'Windows-1252');
    $tags = ['title' => $text(0), 'artist' => $text(30), 'album' => $text(60), 'genre' => (string) ord($data[124])];
    if ($data[122] === "\0") {
        $tags['track'] = ord($data[123]);
    }
    return $tags;
}

function flac_tags($file): array
{
    $tags = [];
    do {
        $header = take($file, 4);
        $type = ord($header[0]) & 0x7F;
        $length = big_endian(substr($header, 1));
        if ($type === 4) {
            $tags = vorbis_comments(take($file, $length));
            if (!Picture::$wanted) {
                return $tags;
            }
        } elseif ($type === 6 && Picture::$wanted) {
            Picture::from_flac(take($file, $length));
        } else {
            fseek($file, $length, SEEK_CUR);
        }
    } while (!(ord($header[0]) & 0x80));
    return $tags;
}

/** The second packet of an Ogg stream holds the comments, and may span many pages. */
function ogg_tags($file): array
{
    rewind($file);
    $packet = '';
    $number = 0;
    $serial = null;
    while (strlen($packet) < LARGEST_TAG) {
        $page = take($file, 27);
        if (!str_starts_with($page, 'OggS')) {
            break;
        }
        $lengths = array_map('ord', str_split(take($file, ord($page[26]))));
        $body = take($file, array_sum($lengths));
        $serial ??= substr($page, 14, 4);
        if (substr($page, 14, 4) !== $serial) {
            continue;
        }
        $at = 0;
        foreach ($lengths as $length) {
            if ($number === 1) {
                $packet .= substr($body, $at, $length);
            }
            $at += $length;
            if ($length === 255) {
                continue; // the packet carries on
            }
            if (++$number === 2) {
                if (str_starts_with($packet, "\x03vorbis")) {
                    return vorbis_comments(substr($packet, 7));
                }
                return str_starts_with($packet, 'OpusTags') ? vorbis_comments(substr($packet, 8)) : [];
            }
        }
    }
    return [];
}

function vorbis_comments(string $data): array
{
    static $names = [
        'TITLE' => 'title', 'ARTIST' => 'artist', 'ALBUMARTIST' => 'albumArtist', 'ALBUM ARTIST' => 'albumArtist',
        'ALBUM' => 'album', 'GENRE' => 'genre', 'TRACKNUMBER' => 'track', 'DISCNUMBER' => 'disc', 'COMPILATION' => 'compilation',
    ];
    $at = 0;
    $number = function () use ($data, &$at): int {
        if ($at + 4 > strlen($data)) {
            throw new RuntimeException('the comments end too early');
        }
        $n = unpack('V', $data, $at)[1];
        $at += 4;
        return $n;
    };
    $at += $number(); // the name of the encoder
    $tags = [];
    for ($left = $number(); $left > 0; $left--) {
        $length = $number();
        $parts = explode('=', substr($data, $at, $length), 2);
        $at += $length;
        $name = strtoupper($parts[0]);
        $key = $names[$name] ?? null;
        if ($key !== null && isset($parts[1])) {
            $tags[$key] ??= $parts[1];
        } elseif (Picture::$wanted && $name === 'METADATA_BLOCK_PICTURE' && isset($parts[1])) {
            Picture::from_flac((string) base64_decode($parts[1]));
        }
    }
    return $tags;
}

/** Walks the nested boxes of an MP4 file down to moov/udta/meta/ilst. */
function mp4_tags($file, int $from, int $until): array
{
    static $names = [
        "\xA9nam" => 'title', "\xA9ART" => 'artist', 'aART' => 'albumArtist', "\xA9alb" => 'album',
        "\xA9gen" => 'genre', 'gnre' => 'genre', 'trkn' => 'track', 'disk' => 'disc', 'cpil' => 'compilation',
    ];
    $tags = [];
    foreach (mp4_boxes($file, $from, $until) as [$type, $body, $end]) {
        if (in_array($type, ['moov', 'udta', 'ilst'], true)) {
            $tags += mp4_tags($file, $body, $end);
        } elseif ($type === 'meta') {
            $tags += mp4_tags($file, $body + 4, $end);
        } elseif ($type === 'covr' && Picture::$wanted && $end - $body >= 16) {
            // May hold several "data" boxes. The first is the main picture.
            fseek($file, $body);
            $value = take($file, $end - $body);
            Picture::offer(substr($value, 16, max(0, big_endian(substr($value, 0, 4)) - 16)), 3);
        } elseif (isset($names[$type]) && $end - $body >= 16) {
            // A "data" box: 8 bytes of header, 4 of type, 4 of language, then the value.
            fseek($file, $body);
            $value = substr(take($file, $end - $body), 16);
            $tags[$names[$type]] ??= match ($type) {
                'trkn', 'disk' => big_endian(substr($value, 2, 2)),
                'gnre' => (string) (big_endian($value) - 1),
                'cpil' => big_endian($value),
                default => $value,
            };
        }
    }
    return $tags;
}

/** The boxes in this part of an MP4 file, each as its type and where its contents start and end. */
function mp4_boxes($file, int $from, int $until): Generator
{
    while ($from + 8 <= $until) {
        fseek($file, $from);
        $header = take($file, 8);
        $size = big_endian(substr($header, 0, 4));
        $body = $from + 8;
        if ($size === 1) {
            $size = big_endian(take($file, 8));
            $body += 8;
        } elseif ($size === 0) {
            $size = $until - $from;
        }
        $end = $from + $size;
        if ($end < $body || $end > $until) {
            return;
        }
        yield [substr($header, 4), $body, $end];
        $from = $end;
    }
}
