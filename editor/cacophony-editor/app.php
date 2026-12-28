<?php
/**
 * Answers the tag editor's requests. index.php, in the public folder, only loads this.
 *
 * Apache asks for the password before PHP starts. This checks that it did, so that a missing
 * .htaccess shuts the editor rather than opening it.
 */
declare(strict_types=1);

/** Room for a picture, which the page shrinks before sending. */
const LARGEST_REQUEST = 6 * 1024 * 1024;
/** Songs are sent this much at a time, so that listening doesn't keep a PHP process busy throughout. */
const PIECE = 1024 * 1024;

ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Resource-Policy: same-origin');
header('Cache-Control: no-store');
header('Strict-Transport-Security: max-age=31536000');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; media-src 'self'; "
    . "img-src 'self' https://coverartarchive.org https://archive.org https://*.archive.org; "
    . "base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

$config = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
$user = $_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? '';
$isSecure = in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true);
if (!$isSecure || $user === '' || !hash_equals((string) ($config['user'] ?? ''), $user)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("The tag editor is locked. Check that .htaccess was uploaded, and the user name in config.php.\n");
}

try {
    start($config, $user);
} catch (Throwable $e) {
    if (!is_file(($config['player'] ?? '') . '/tags.php')) {
        $message = 'There is no tags.php in the player’s folder. Check “player” in config.php, and upload the latest player.';
    } else {
        $message = $e instanceof Problem ? $e->getMessage() : 'Something went wrong. The details are in the site’s error log.';
    }
    if (!$e instanceof Problem) {
        error_log("Tag editor: $e");
    }
    answer(['error' => $message], $e instanceof Problem ? 400 : 500);
}

function start(array $config, string $user): void
{
    require $config['player'] . '/tags.php';
    require __DIR__ . '/id3.php';
    require __DIR__ . '/library.php';
    require __DIR__ . '/lookup.php';
    ini_set('memory_limit', '256M');
    set_time_limit(120);

    $data = __DIR__ . '/data';
    $library = new Library($config['folders'], $data);
    // One request at a time, so that two edits can't trip over each other.
    $lock = fopen("$data/lock", 'c');
    $token = token($data, $user);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (isset($_GET['picture'])) {
            flock($lock, LOCK_SH);
            show_picture($library, text($_GET, 'picture'), isset($_GET['small']) ? 132 : 300);
        } elseif (isset($_GET['listen'])) {
            send_song($library->path(text($_GET, 'listen')));
        } else {
            show_page($token);
        }
        return;
    }
    // Browsers send the password by themselves, even when another website starts the request. Another
    // website can't read the token or send this header, though.
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $site !== 'same-origin' || !hash_equals($token, $_SERVER['HTTP_X_TOKEN'] ?? '')) {
        answer(['error' => 'That request didn’t come from this page. Reload it and try again.'], 403);
        return;
    }
    $request = json_decode((string) file_get_contents('php://input', false, null, 0, LARGEST_REQUEST), true);
    if (!is_array($request)) {
        throw new Problem('The request couldn’t be read.');
    }
    $lookup = new Lookup((string) ($config['contact'] ?? ''), $data);
    $do = text($request, 'do');
    // Waiting for other websites mustn't hold up everything else.
    if (!in_array($do, ['search', 'release'], true)) {
        flock($lock, LOCK_EX);
    }
    answer(act($do, $request, $library, $lookup));
}

function act(string $do, array $request, Library $library, Lookup $lookup): array
{
    $id = fn() => text($request, 'id');
    switch ($do) {
        case 'list':
            return $library->songs(8);
        case 'open':
            return details($library, $id());
        case 'save':
            $library->save($id(), changes($request['changes'] ?? null));
            break;
        case 'undo':
            $library->undo($id());
            break;
        case 'cover':
            if ($library->is_mixed($id())) {
                throw new Problem('This folder holds several albums, so the player would ignore a cover.jpg. Put the picture inside the MP3s instead.');
            }
            $library->save_cover($id(), $lookup->cover(art_id($request)));
            break;
        case 'undo-cover':
            $library->undo_cover($id());
            break;
        case 'embed':
            $library->path($id(), true);
            $picture = resize($lookup->cover(art_id($request)), 800);
            $library->embed($id(), $picture ?? throw new Problem('Couldn’t shrink that picture.'));
            break;
        case 'upload':
            $image = $request['image'] ?? null;
            $image = is_string($image) ? base64_decode($image, true) : false;
            return ['art' => $lookup->keep($image ?: throw new Problem('The picture didn’t arrive. It may be too large.'))];
        case 'search':
            $artist = text($request, 'artist');
            return ['albums' => ($request['kind'] ?? '') === 'song'
                ? $lookup->songs(text($request, 'title'), $artist)
                : $lookup->albums(text($request, 'title'), $artist)];
        case 'release':
            return $lookup->release(release_id($request));
        default:
            throw new Problem('Unknown request.');
    }
    return ['song' => $library->refresh($id())] + details($library, $id());
}

/** What the editing page needs to know about one song. */
function details(Library $library, string $id): array
{
    $path = $library->path($id);
    $details = [
        'seconds' => null,
        'mixed' => $library->is_mixed($id),
        'cover' => $library->folder_cover($id) !== null,
        'undo' => $library->can_undo($id),
        'undoCover' => $library->can_undo_cover($id),
    ];
    try {
        $details['seconds'] = song_length($path) ?: null;
    } catch (Throwable) {
        // Damaged or unusual. Only matching is a little less sure.
    }
    try {
        $library->path($id, true);
        $tag = Id3::read($path);
        $details += ['fields' => $tag->fields(), 'picture' => $tag->picture() !== null];
    } catch (Problem $e) {
        $details['problem'] = $e->getMessage();
    }
    return $details;
}

/** @return array<string, string> */
function changes(mixed $given): array
{
    if (!is_array($given) || !$given || array_diff_key($given, FIELDS)) {
        throw new Problem('There is nothing to save.');
    }
    foreach ($given as $field => $value) {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 500) {
            throw new Problem('One of the values is too long or can’t be read.');
        }
        $value = trim(preg_replace('/[\p{Cc}\s]+/u', ' ', $value));
        if ($value !== '' && $field === 'year' && !preg_match('/^\d{4}$/D', $value)) {
            throw new Problem('The year needs four digits.');
        }
        if ($value !== '' && in_array($field, ['track', 'disc'], true) && !preg_match('/^\d{1,3}(\/\d{1,3})?$/D', $value)) {
            throw new Problem("The $field needs to be a number such as 3, or 3/12.");
        }
        $given[$field] = $value;
    }
    return $given;
}

function text(array $from, string $key): string
{
    $value = $from[$key] ?? '';
    if (!is_string($value) || strlen($value) > 1000) {
        throw new Problem('The request couldn’t be read.');
    }
    return trim($value);
}

function release_id(array $request): string
{
    $id = text($request, 'release');
    return preg_match(MBID, $id) ? $id : throw new Problem('That isn’t an album from the search.');
}

/** Which picture to save: an album's from the search, or one that was just uploaded. */
function art_id(array $request): string
{
    $id = text($request, 'art');
    return preg_match(MBID, $id) || preg_match(UPLOAD, $id) ? $id : throw new Problem('That isn’t a picture that was offered.');
}

/** Proves that a request came from the editor's own page. */
function token(string $data, string $user): string
{
    $file = "$data/secret";
    if (!is_file($file)) {
        write_whole($file, random_bytes(32));
    }
    $secret = (string) file_get_contents($file);
    if (strlen($secret) !== 32) {
        throw new Problem('The file data/secret is damaged. Delete it and reload.');
    }
    return hash_hmac('sha256', $user, $secret);
}

function answer(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** The picture the player would use for this song's album, drawn again so that only a real image is ever sent. */
function show_picture(Library $library, string $id, int $size): void
{
    $files = $library->picture_files($id);
    // The browser keeps its copy, but asks each time whether anything it came from has changed.
    $state = [$size];
    foreach ([...$files['images'], ...$files['songs']] as $path) {
        $state[] = [$path, filemtime($path), filesize($path)];
    }
    $mark = '"' . sha1(json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) . '"';
    header('Cache-Control: private, no-cache');
    header("ETag: $mark");
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $mark) {
        http_response_code(304);
        return;
    }
    foreach ($files['images'] as $path) {
        if (filesize($path) <= LARGEST_TAG && send_picture((string) file_get_contents($path), $size)) {
            return;
        }
    }
    foreach ($files['songs'] as $path) {
        if (send_picture((string) Picture::inside($path), $size)) {
            return;
        }
    }
    header_remove('ETag');
    http_response_code(404);
}

function send_picture(string $image, int $size): bool
{
    $jpeg = $image === '' ? null : resize($image, $size);
    if ($jpeg === null) {
        return false;
    }
    header('Content-Type: image/jpeg');
    echo $jpeg;
    return true;
}

/** Sends a song to listen to, or the part of it that the browser asks for. */
function send_song(string $path): void
{
    $file = fopen($path, 'rb');
    if ($file === false) {
        throw new Problem('The song could not be opened.');
    }
    $about = fstat($file);
    $size = $about['size'];
    $mark = '"' . $about['mtime'] . '-' . $size . '"';
    [$from, $until] = [0, $size - 1];
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    // A song that was edited since the last piece has to be sent from the start.
    $isSame = ($_SERVER['HTTP_IF_RANGE'] ?? $mark) === $mark;
    if ($isSame && preg_match('/^bytes=(\d{0,15})-(\d{0,15})$/D', $range, $m) && $m[1] . $m[2] !== '') {
        if ($m[1] === '') {
            $from = max(0, $size - (int) $m[2]); // the last so many bytes
        } else {
            $from = (int) $m[1];
            $until = $m[2] === '' ? $until : min($until, (int) $m[2]);
        }
        if ($from > $until) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            return;
        }
        // Browsers ask for the rest when they need it.
        $until = min($until, $from + PIECE - 1);
        http_response_code(206);
        header("Content-Range: bytes $from-$until/$size");
    }
    header('Content-Type: ' . match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
        'm4a' => 'audio/mp4',
        'flac' => 'audio/flac',
        'ogg', 'opus' => 'audio/ogg',
        'wav' => 'audio/wav',
        default => 'audio/mpeg',
    });
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, no-cache');
    header("ETag: $mark");
    header('Content-Length: ' . ($until - $from + 1));
    while (ob_get_level()) {
        ob_end_clean(); // so that a whole song isn't gathered in memory
    }
    fseek($file, $from);
    for ($left = $until - $from + 1; $left > 0 && !feof($file) && !connection_aborted(); $left -= strlen($data)) {
        echo $data = (string) fread($file, min(65536, $left));
        flush();
    }
}

function show_page(string $token): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo <<<HTML
        <!doctype html>
        <html lang="en">
        <head>
          <meta charset="utf-8">
          <meta name="viewport" content="width=device-width, initial-scale=1">
          <meta name="robots" content="noindex">
          <meta name="token" content="$token">
          <title>Cacophony tag editor</title>
          <link rel="stylesheet" href="editor.css">
          <script type="module" src="editor.js"></script>
        </head>
        <body>
          <main id="view"><p class="quiet">Loading your music…</p></main>
          <div id="toast" role="status"></div>
        </body>
        </html>
        HTML;
}
