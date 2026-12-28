<?php
/**
 * Tests the editor on copies of the sample music, in a temporary folder:
 *
 *   php editor/tests/run.php               everything
 *   php editor/tests/run.php tags          only this part: tags, library or web
 *
 * None of it uses the internet.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
define('REPO', str_replace('\\', '/', dirname(__DIR__, 2)));
foreach (['public/tags', 'editor/cacophony-editor/id3', 'editor/cacophony-editor/library', 'editor/cacophony-editor/lookup'] as $name) {
    require REPO . "/$name.php";
}
define('WORK', str_replace('\\', '/', realpath(sys_get_temp_dir())) . '/tag-editor-test-' . bin2hex(random_bytes(6)));
const PIECE_SIZE = 1024 * 1024; // as in app.php
$failures = 0;
$checks = 0;
$parts = array_slice($argv, 1) ?: ['tags', 'library', 'web'];
mkdir(WORK);
try {
    foreach ($parts as $part) {
        ['tags' => 'test_tags', 'library' => 'test_library', 'web' => 'test_web'][$part]();
    }
} finally {
    remove(WORK);
}
echo "$checks checks, $failures failed\n";
exit($failures ? 1 : 0);

// ---------------------------------------------------------------- helpers

function check(string $what, mixed $is, mixed $should = true): void
{
    global $checks, $failures;
    $checks++;
    if ($is !== $should) {
        $failures++;
        echo "FAILED: $what\n  should be ", var_export($should, true), "\n  but is    ", substr(var_export($is, true), 0, 500), "\n";
    }
}

/** What the function complained about, or null. */
function problem(callable $do): ?string
{
    try {
        $do();
        return null;
    } catch (Problem $e) {
        return $e->getMessage();
    }
}

function remove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
    } elseif (is_dir($path)) {
        foreach (array_diff(scandir($path), ['.', '..']) as $name) {
            remove("$path/$name");
        }
        rmdir($path);
    }
}

function copy_folder(string $from, string $to): void
{
    mkdir($to, 0777, true);
    foreach (array_diff(scandir($from), ['.', '..', 'data', 'config.php', 'passwords']) as $name) {
        is_dir("$from/$name") ? copy_folder("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
    }
}

/** The sound itself, without tags. */
function sound(): string
{
    static $sound = null;
    if ($sound === null) {
        $path = REPO . '/sample/library/Lanterns/01 Last Stop.mp3';
        $sound = substr(file_get_contents($path), Id3::read($path)->length);
    }
    return $sound;
}

function frame3(string $id, string $data, int $flags = 0): string
{
    return $id . pack('N', strlen($data)) . pack('n', $flags) . $data;
}

function safe(int $n): string
{
    return chr($n >> 21 & 127) . chr($n >> 14 & 127) . chr($n >> 7 & 127) . chr($n & 127);
}

function frame4(string $id, string $data, int $flags = 0): string
{
    return $id . safe(strlen($data)) . pack('n', $flags) . $data;
}

function tag(int $version, string $frames, int $flags = 0): string
{
    return 'ID3' . chr($version) . "\0" . chr($flags) . safe(strlen($frames)) . $frames;
}

function old_tag(string $title, string $artist, int $genre = 17): string
{
    return 'TAG' . str_pad($title, 30, "\0") . str_pad($artist, 30, "\0") . str_repeat("\0", 30) . '1999' . str_pad('a note', 28, "\0") . "\0\x07" . chr($genre);
}

/** Edits a file made of these parts, and checks that the sound survives. */
function edit(string $what, string $start, array $changes, string $end = ''): Id3
{
    $path = WORK . '/edit.mp3';
    file_put_contents($path, $start . sound() . $end);
    $tag = Id3::read($path);
    [$length, $oldLength] = [$tag->length, strlen($tag->old)];
    $tag->change($changes);
    replace_tags($path, $length, $oldLength, $tag->bytes(), $tag->old);
    $after = Id3::read($path);
    check("$what: the sound is unchanged", substr(file_get_contents($path), $after->length, strlen(sound())) === sound());
    foreach ($changes as $field => $value) {
        check("$what: $field was saved", $after->fields()[$field], $value);
    }
    // The scan has its own reader, so agreeing with it means more than agreeing with ourselves.
    $seen = read_tags($path);
    foreach (array_diff_key($after->fields(), ['year' => 1]) as $field => $value) {
        // The scan uses the first of several values.
        $value = in_array($field, ['track', 'disc'], true) ? (int) $value : explode('; ', $value)[0];
        check("$what: the scan sees the same $field", (string) ($seen[$field] ?? ''), $value ? (string) $value : '');
    }
    return $after;
}

// ---------------------------------------------------------------- tags

function test_tags(): void
{
    $all = ['title' => 'Þetta – 東京', 'artist' => 'Plain', 'albumArtist' => 'Björk', 'album' => 'New "album" <b>', 'genre' => 'Trip-Hop', 'year' => '2001', 'track' => '4/12', 'disc' => '2'];

    foreach (audio_files(REPO . '/sample/library') as $sample) {
        if (!str_ends_with($sample, '.mp3')) {
            continue;
        }
        $name = basename($sample);
        $data = file_get_contents($sample);
        $before = Id3::read($sample);
        $start = substr($data, 0, $before->length);
        $same = Id3::read($sample);
        $same->change([]);
        check("$name: reading and writing changes nothing", $same->frames === $before->frames);
        $path = WORK . '/sample.mp3';
        copy($sample, $path);
        $tag = Id3::read($path);
        $tag->change(['title' => 'Short']);
        replace_tags($path, $before->length, strlen($before->old), $tag->bytes(), $tag->old);
        check("$name: a small edit keeps the size", filesize($path), strlen($data));
        check("$name: only the start differs", substr(file_get_contents($path), $before->length) === substr($data, $before->length));
        check("$name: the picture is kept", $tag->picture() === $before->picture());
        check("$name: the length is the same", song_length($path) === song_length($sample));
        replace_tags($path, $tag->length, strlen($tag->old), $start, $before->old);
        check("$name: undo is exact", file_get_contents($path) === $data);
    }

    $after = edit('no tag', '', $all);
    check('no tag: makes version 2.3', $after->version, 3);
    $after = edit('only an old tag', '', ['title' => 'New'], old_tag('Old title', 'Old artist'));
    check('only an old tag: the artist is carried over', $after->fields()['artist'], 'Old artist');
    check('only an old tag: so are the year, genre and track', [$after->fields()['year'], $after->fields()['genre'], $after->fields()['track']], ['1999', 'Rock', '7']);
    check('only an old tag: the note is kept', substr($after->old, 97, 6), 'a note');
    edit('clearing a field in both tags', tag(3, frame3('TIT2', "\0Title") . frame3('TPE1', "\0Artist")), ['artist' => '', 'genre' => ''], old_tag('Title', 'Artist'));

    $private = frame3('PRIV', "owner\0\xFF\x00\xFF\x00\xE0binary") . frame3('COMM', "\0eng\0a comment") . frame3('TXXX', "\0key\0value");
    $after = edit('2.3', tag(3, frame3('TIT2', "\0One") . $private . frame3('TIT2', "\0Two")), $all);
    check('2.3: other parts are kept exactly', str_contains($after->bytes(), $private));
    check('2.3: a repeated title is removed', count(array_filter($after->frames, fn($f) => $f['id'] === 'TIT2')), 1);

    $body = frame3('TIT2', "\x01\xFF\xFEA\0\xFF\0") . $private;
    $after = edit('2.3 unsynchronised', tag(3, str_replace("\xFF", "\xFF\0", $body), 0x80), ['album' => 'X']);
    check('2.3 unsynchronised: decoded once', $after->fields()['title'], 'Aÿ');
    check('2.3 unsynchronised: other parts are kept', str_contains($after->bytes(), $private));

    $after = edit('2.3 with an extended header', tag(3, pack('N', 6) . "\0\0\0\0\0\0" . frame3('TPE1', "\0Someone"), 0x40), ['title' => 'T']);
    check('2.3 with an extended header: the artist is kept', $after->fields()['artist'], 'Someone');
    $after = edit('2.4 with an extended header', tag(4, safe(6) . "\x01\0" . frame4('TPE1', "\0Someone"), 0x40), ['title' => 'T']);
    check('2.4 with an extended header: the artist is kept', $after->fields()['artist'], 'Someone');

    $after = edit('2.4', tag(4, frame4('TIT2', "\x03One") . frame4('TPE1', "\x03A\0B") . frame4('TDRC', "\x031959-08-17")), ['title' => 'Ný']);
    check('2.4: several artists are shown together', $after->fields()['artist'], 'A; B');
    check('2.4: and stay separate', str_contains($after->bytes(), "\x03A\0B"));
    check('2.4: a full date is kept', str_contains($after->bytes(), '1959-08-17'));
    check('2.4: stays 2.4', $after->version, 4);
    edit('2.4 every field', tag(4, frame4('TYER', "\0" . '1990')), $all);

    $picture = "\0image/jpeg\0\x03\0\xFF\xD8\xFF\0\xE0" . str_repeat('x', 300);
    $flat = str_replace("\xFF\0", "\xFF\0\0", $picture);
    $after = edit('2.4 unsynchronised', tag(4, frame4('APIC', $flat, 2), 0x80), ['title' => 'T']);
    check('2.4 unsynchronised: the picture is right', $after->picture() === substr($picture, 14));
    $after = edit('2.4 with iTunes lengths', tag(4, frame3('APIC', $picture) . frame4('TPE1', "\0Someone")), ['title' => 'T']);
    check('2.4 with iTunes lengths: the picture is right', $after->picture() === substr($picture, 14));
    check('2.4 with iTunes lengths: so is the artist', $after->fields()['artist'], 'Someone');
    $footer = tag(4, frame4('TIT2', "\0T"), 0x10);
    $after = edit('2.4 with a footer', $footer . '3DI' . substr($footer, 3, 7), ['title' => 'U']);

    $two = fn(string $id, string $data) => $id . substr(pack('N', strlen($data)), 1) . $data;
    $after = edit('2.2', tag(2, $two('TT2', "\0Old") . $two('PIC', "\0PNG\x03\0" . 'imagedata') . $two('COM', "\0eng\0hello") . $two('TP1', "\0Someone")), ['title' => 'New']);
    check('2.2: the picture is carried over', $after->picture(), 'imagedata');
    check('2.2: the artist is carried over', $after->fields()['artist'], 'Someone');
    check('2.2: the comment is carried over', str_contains($after->bytes(), "\0eng\0hello"));

    $after = edit('packed frames', tag(3, frame3('TIT2', "\0\0\0\x09squashed", 0x80) . frame3('TCOM', "\0\0\0\x09squashed", 0x80)), ['artist' => 'A']);
    check('packed frames: are left alone', substr_count($after->bytes(), 'squashed'), 2);

    // Pictures
    $path = WORK . '/picture.mp3';
    file_put_contents($path, tag(3, frame3('APIC', "\0image/png\0\x04\0back") . frame3('APIC', "\0image/png\0\0\0other")) . sound());
    $tag = Id3::read($path);
    $tag->set_cover('front');
    check('a new cover is used', $tag->picture(), 'front');
    check('a new cover leaves the back', str_contains($tag->bytes(), "\x04\0back"));
    check('a new cover replaces an unlabelled one', str_contains($tag->bytes(), 'other'), false);

    // Files that must be refused
    $refused = function (string $what, string $data): void {
        $path = WORK . '/refused.mp3';
        file_put_contents($path, $data);
        check("$what is refused", problem(fn() => Id3::read($path)) !== null);
    };
    $refused('an empty file', '');
    $refused('text', str_repeat('hello ', 1000));
    $refused('a FLAC file', 'fLaC' . sound());
    $refused('a FLAC file with a tag', tag(3, frame3('TIT2', "\0T")) . 'fLaC' . sound());
    $refused('a tag longer than the file', "ID3\x03\0\0\x7F\x7F\x7F\x7F" . sound());
    $refused('a broken part', tag(3, frame3('TIT2', "\0T") . "TPE1\0\0\xFF\xFF\0\0abc") . sound());
    $refused('nonsense in a tag', tag(3, frame3('TIT2', "\0T") . 'nonsense words') . sound());
    $refused('an unknown version', tag(5, 'xxxx') . sound());
    $refused('an unknown 2.2 part', tag(2, $two('ZZZ', "\0x")) . sound());
    $refused('a second tag', tag(3, frame3('TIT2', "\0T")) . tag(3, frame3('TIT2', "\0T")) . sound());

    // Random damage must either be refused or leave a tag that reads back the same.
    mt_srand(1);
    $good = tag(4, frame4('TIT2', "\x03One") . $private . frame4('TPE1', "\x01\xFF\xFEA\0B\0") . frame4('APIC', $picture) . str_repeat("\0", 50));
    $path = WORK . '/fuzz.mp3';
    $sound = substr(sound(), 0, 8000);
    $bad = 0;
    for ($i = 0; $i < 3000; $i++) {
        $data = $good;
        for ($n = mt_rand(1, 6); $n > 0; $n--) {
            $data[mt_rand(3, strlen($data) - 1)] = chr(mt_rand(0, 255));
        }
        file_put_contents($path, $data . $sound);
        try {
            $tag = Id3::read($path);
            $tag->change(['title' => 'Two']);
            file_put_contents($path, $tag->bytes() . $sound);
            $again = Id3::read($path);
            $bad += $again->fields()['title'] === 'Two' && $again->fields() === $tag->fields() ? 0 : 1;
        } catch (Problem) {
            // refused
        }
    }
    check('random damage never makes a wrong tag', $bad, 0);

    // A failed write leaves the song alone.
    $path = WORK . '/safe.mp3';
    file_put_contents($path, sound());
    check('a wrong length is noticed', problem(fn() => replace_tags($path, 0, strlen(sound()) + 5, 'x', '')) !== null);
    check('and the song is unchanged', file_get_contents($path) === sound());
    check('and nothing is left behind', glob(WORK . '/.tag-editor-*'), []);
}

// ---------------------------------------------------------------- library

function test_library(): void
{
    copy_folder(REPO . '/sample/library', WORK . '/library');
    mkdir(WORK . '/outside');
    file_put_contents(WORK . '/outside/secret.mp3', sound());
    $data = WORK . '/data';
    $make = fn() => new Library([WORK . '/library'], $data);
    $library = $make();
    $first = $library->songs(0);
    check('the list stops when time runs out', [$first['songs'], $first['left']], [[], 8]);
    $songs = $library->songs(30)['songs'];
    check('every song is listed', count($songs), 8);
    $ids = array_column($songs, 'id', 'file');
    $queue = $ids['01 Queue.mp3'];
    $path = WORK . '/library/Turnstiles/01 Queue.mp3';
    $original = file_get_contents($path);

    check('a path is not an id', problem(fn() => $library->path('../outside/secret.mp3')) !== null);
    check('a made-up id is refused', problem(fn() => $library->path('s' . str_repeat('0', 20))) !== null);
    check('a FLAC can’t be edited', problem(fn() => $library->save($ids['02 Low Tide.flac'], ['title' => 'x'])), 'Only MP3 files can be edited.');
    if (@symlink(WORK . '/outside', WORK . '/library/link') && @symlink(WORK . '/outside/secret.mp3', WORK . '/library/link.mp3')) {
        $linked = array_column($make()->songs(30)['songs'], 'id', 'file');
        check('a linked folder isn’t listed', isset($linked['secret.mp3']), false);
        check('a linked file can’t be opened', problem(fn() => $make()->path($linked['link.mp3'])) !== null);
        unlink(WORK . '/library/link');
        unlink(WORK . '/library/link.mp3');
    } else {
        echo "Skipped the checks on links, which this computer doesn't allow.\n";
        @rmdir(WORK . '/library/link');
    }

    $library->save($queue, ['title' => 'Changed']);
    check('a save asks for a scan', is_file("$data/rescan-needed"));
    check('the list has the new title', $library->refresh($queue)['title'], 'Changed');
    check('and still does after a reload', array_column($make()->songs(30)['songs'], 'title', 'id')[$queue], 'Changed');
    $library->undo($queue);
    check('undo is exact', file_get_contents($path) === $original);
    check('undo works once', problem(fn() => $library->undo($queue)), 'There is nothing to undo.');
    $library->save($queue, ['title' => 'Jump the Queue']);
    check('saving the same value does nothing', $library->can_undo($queue), false);

    for ($i = 1; $i <= 12; $i++) {
        $library->save($queue, ['title' => "Version $i"]);
    }
    check('few undo steps are kept', count(glob("$data/undo/$queue-*")), UNDO_STEPS + 1);
    $titles = [];
    while ($library->can_undo($queue)) {
        $library->undo($queue);
        $titles[] = Id3::read($path)->fields()['title'];
    }
    check('undo goes back in order, then to the original', $titles, ['Version 11', 'Version 10', 'Version 9', 'Version 8', 'Version 7', 'Jump the Queue']);
    check('the original is exact', file_get_contents($path) === $original);

    // cover.jpg
    $folder = dirname($path);
    $one = shrink(file_get_contents(REPO . '/sample/library/Lanterns/cover.jpg'), 100);
    $two = shrink(file_get_contents(REPO . '/sample/library/Lanterns/cover.jpg'), 50);
    $library->save_cover($queue, $one);
    $library->save_cover($queue, $two);
    check('the cover is saved', file_get_contents("$folder/cover.jpg") === $two);
    $library->undo_cover($queue);
    check('undo brings back the last cover', file_get_contents("$folder/cover.jpg") === $one);
    file_put_contents("$folder/cover.jpg", 'mine');
    check('undo leaves someone else’s cover', problem(fn() => $library->undo_cover($queue)) !== null && file_get_contents("$folder/cover.jpg") === 'mine');
    file_put_contents("$folder/cover.jpg", $one);
    $library->undo_cover($queue);
    check('undo removes a cover the editor added', is_file("$folder/cover.jpg"), false);
    file_put_contents("$folder/cover.gif", 'x');
    check('a cover that would win is reported', problem(fn() => $library->save_cover($queue, $one)) !== null);
    unlink("$folder/cover.gif");

    $library->embed($queue, $one);
    check('a picture goes inside', Picture::inside($path) === $one);
    $library->undo($queue);
    check('and comes out again', file_get_contents($path) === $original);
    check('a folder with one album isn’t mixed', $library->is_mixed($queue), false);
    $library->save($queue, ['album' => 'Another']);
    $library->refresh($queue);
    check('a folder with two albums is', $library->is_mixed($queue), true);

    foreach (['https://musicbrainz.org/x', 'https://ia801607.us.archive.org/1', 'https://coverartarchive.org/'] as $url) {
        check("$url is allowed", Lookup::is_allowed($url));
    }
    foreach (['http://musicbrainz.org/', 'https://evilarchive.org/', 'https://archive.org.evil.com/', 'https://127.0.0.1/', 'file:///etc/passwd',
        'https://user@archive.org/', 'https://archive.org:8080/', "https://evil.com/\n.archive.org", 'https://evil.com\\.archive.org/'] as $url) {
        check("$url is not allowed", Lookup::is_allowed($url), false);
    }
}

// ---------------------------------------------------------------- web

function test_web(): void
{
    $site = WORK . '/site';
    copy_folder(REPO . '/editor/cacophony-editor', "$site/cacophony-editor");
    copy_folder(REPO . '/editor/web', "$site/web");
    copy_folder(REPO . '/sample/library', "$site/player/library");
    copy(REPO . '/public/scan.php', "$site/player/scan.php");
    copy(REPO . '/public/tags.php', "$site/player/tags.php");
    $config = fn(array $more = []) => file_put_contents("$site/cacophony-editor/config.php", '<?php return ' . var_export($more + [
        'user' => 'me', 'player' => "$site/player", 'folders' => ["$site/player/library"], 'contact' => '',
    ], true) . ';');
    $config();
    $servers = [];
    $serve = function (int $port, array $settings) use ($site, &$servers): void {
        $command = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$site/web", REPO . '/editor/tests/router.php'];
        $servers[] = proc_open($command, [['pipe', 'r'], ['file', "$site/log-$port", 'w'], ['file', "$site/log-$port", 'a']], $pipes, null, $settings + getenv());
        for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port, $a, $b, 0.1); $i++) {
            usleep(50_000);
        }
    };
    $port = mt_rand(20000, 40000);
    try {
        $serve($port, []);
        $serve($port + 1, ['EDITOR_LOCKED' => '1']);
        $serve($port + 2, ['EDITOR_USER' => 'someone-else']);

        [$status, $page] = visit($port, '/');
        check('the page opens', $status, 200);
        preg_match('/name="token" content="([0-9a-f]{64})"/', $page, $m);
        $token = $m[1] ?? '';
        check('the page has a token', $token !== '');
        $ask = fn(array $body, array $headers = [], int $to = 0) => visit($port + $to, '/', $body, $headers + ['X-Token' => $token]);

        check('without Apache’s password check it is locked', visit($port + 1, '/')[0], 403);
        check('and tells nothing', str_contains(visit($port + 1, '/')[1], $token), false);
        check('and so are requests', $ask(['do' => 'list'], [], 1)[0], 403);
        check('a made-up user name header doesn’t help', visit($port + 1, '/', null, ['Remote-User' => 'me', 'Https' => 'on', 'Authorization' => 'Basic bWU6eA=='])[0], 403);
        check('another user is refused', visit($port + 2, '/')[0], 403);
        check('a request without the token is refused', $ask(['do' => 'list'], ['X-Token' => ''])[0], 403);
        check('a request with a wrong token is refused', $ask(['do' => 'list'], ['X-Token' => str_repeat('0', 64)])[0], 403);
        check('a request from another website is refused', $ask(['do' => 'list'], ['Sec-Fetch-Site' => 'cross-site'])[0], 403);

        [$status, $list] = $ask(['do' => 'list']);
        $list = json_decode($list, true);
        check('the list is sent', [$status, count($list['songs'] ?? [])], [200, 8]);
        check('it doesn’t give away where files are', str_contains(json_encode($list), 'tag-editor-test'), false);
        $ids = array_column($list['songs'], 'id', 'file');
        $id = $ids['01 Last Stop.mp3'];
        $open = json_decode($ask(['do' => 'open', 'id' => $id])[1], true);
        check('a song opens', $open['fields']['title'] ?? null, 'Last Stop');
        check('a FLAC says why it can’t be edited', json_decode($ask(['do' => 'open', 'id' => $ids['02 Low Tide.flac']])[1], true)['problem'] ?? null, 'Only MP3 files can be edited.');

        $bad = '<img src=x onerror=alert(1)>';
        [$status, $saved] = $ask(['do' => 'save', 'id' => $id, 'changes' => ['title' => $bad, 'year' => '2020']]);
        check('a song is saved', [$status, json_decode($saved, true)['fields']['title'] ?? null], [200, $bad]);
        foreach ([[], ['path' => 'x'], ['title' => ['x']], ['year' => '20'], ['track' => '1; rm'], ['title' => str_repeat('x', 501)]] as $changes) {
            check('these changes are refused: ' . substr(json_encode($changes), 0, 40), $ask(['do' => 'save', 'id' => $id, 'changes' => $changes])[0], 400);
        }
        foreach (['../../etc/passwd', '', "s\0", ['x']] as $wrong) {
            check('this id is refused: ' . json_encode($wrong), $ask(['do' => 'open', 'id' => $wrong])[0], 400);
        }
        check('an album id must look like one', $ask(['do' => 'cover', 'id' => $id, 'art' => '../../x'])[0], 400);
        check('an unknown request is refused', $ask(['do' => 'delete', 'id' => $id])[0], 400);
        check('lookups wait for a contact', str_contains($ask(['do' => 'search', 'title' => 'x'])[1], 'contact'));
        [$status, $image, $type] = visit($port, "/?picture=$id");
        check('a picture is sent', [$status, $type, getimagesizefromstring($image)[2] ?? null], [200, 'image/jpeg', IMAGETYPE_JPEG]);

        $see = function (string $id, string $more = '', array $headers = []) use ($port): array {
            $mark = '';
            $curl = curl_init("http://127.0.0.1:$port/?picture=$id$more");
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$mark): int {
                    if (stripos($line, 'etag:') === 0) {
                        $mark = trim(substr($line, 5));
                    }
                    return strlen($line);
                }]);
            $image = (string) curl_exec($curl);
            return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $image, $mark];
        };
        [, $small, $mark] = $see($id, '&small=1');
        check('a thumbnail is small', max(array_slice(getimagesizefromstring($small), 0, 2)) <= 132);
        check('an unchanged picture isn’t sent again', array_slice($see($id, '&small=1', ["If-None-Match: $mark"]), 0, 2), [304, '']);
        check('pictures are locked too', visit($port + 1, "/?picture=$id")[0], 403);
        check('a song without a picture shows its album’s', $see($ids['03 Untitled.ogg'])[0], 200);
        check('an album without one has none', $see($ids['01 Queue.mp3'])[0], 404);
        // Listening
        $song = file_get_contents("$site/player/library/Turnstiles/01 Queue.mp3");
        $hear = fn(array $headers = [], string $more = '', int $to = 0) => visit($port + $to, '/?listen=' . ($more ?: $ids['01 Queue.mp3']), null, $headers);
        check('a whole song is sent', $hear() === [200, $song, 'audio/mpeg']);
        check('part of a song is sent', array_slice($hear(['Range' => 'bytes=100-199']), 0, 2) === [206, substr($song, 100, 100)]);
        check('the rest of a song is sent', array_slice($hear(['Range' => 'bytes=1000-']), 0, 2) === [206, substr($song, 1000)]);
        check('the end of a song is sent', array_slice($hear(['Range' => 'bytes=-50']), 0, 2) === [206, substr($song, -50)]);
        check('nothing is past the end', $hear(['Range' => 'bytes=99999999-'])[0], 416);
        check('an edited song starts again', $hear(['Range' => 'bytes=100-199', 'If-Range' => '"old"'])[0], 200);
        check('a FLAC can be heard', $hear([], $ids['02 Low Tide.flac'])[2], 'audio/flac');
        check('only songs in the list can be heard', $hear([], '../../cacophony-editor/config.php')[0], 400);
        check('songs are locked too', $hear([], '', 1)[0], 403);
        file_put_contents("$site/player/library/Turnstiles/long.wav", str_repeat('x', PIECE_SIZE * 2 + 5));
        $long = array_column(json_decode($ask(['do' => 'list'])[1], true)['songs'], 'id', 'file')['long.wav'];
        check('a long song comes in pieces', strlen($hear(['Range' => 'bytes=0-'], $long)[1]), PIECE_SIZE);
        check('down to the last piece', strlen($hear(['Range' => 'bytes=' . PIECE_SIZE * 2 . '-'], $long)[1]), 5);
        unlink("$site/player/library/Turnstiles/long.wav");

        // Discs share the picture in the folder above.
        mkdir("$site/player/library/Set/CD 1", 0777, true);
        copy("$site/player/library/Turnstiles/02 Brass Tax.mp3", "$site/player/library/Set/CD 1/disc.mp3");
        $disc = Id3::read($path = "$site/player/library/Set/CD 1/disc.mp3");
        $length = $disc->length;
        $disc->change(['album' => 'Set']);
        replace_tags($path, $length, 0, $disc->bytes(), $disc->old);
        copy("$site/player/library/Lanterns/cover.jpg", "$site/player/library/Set/cover.jpg");
        $discId = array_column(json_decode($ask(['do' => 'list'])[1], true)['songs'], 'id', 'file')['disc.mp3'];
        [$status, , $mark] = $see($discId);
        check('a disc uses the picture above it', $status, 200);
        copy("$site/player/library/Björk/01 Fjörður.mp3", "$site/player/library/Set/loose.mp3");
        $ask(['do' => 'list']);
        check('unless that folder has songs of its own', $see($discId)[0], 404);
        remove("$site/player/library/Set");
        $ask(['do' => 'list']);

        // Pictures from the person using it
        $upload = fn(string $image, array $headers = [], int $to = 0) => $ask(['do' => 'upload', 'image' => base64_encode($image)], $headers, $to);
        $photo = file_get_contents(REPO . '/sample/library/Lanterns/cover.jpg');
        check('an upload without Apache’s check is refused', $upload($photo, [], 1)[0], 403);
        check('an upload without the token is refused', $upload($photo, ['X-Token' => ''])[0], 403);
        foreach (['', 'hello', '<?php echo 1;', '<svg xmlns="http://www.w3.org/2000/svg"/>', substr($photo, 0, 20), "GIF89a<?php echo 1;"] as $wrong) {
            check('this is refused as a picture: ' . substr(json_encode($wrong, JSON_INVALID_UTF8_SUBSTITUTE), 0, 40), $upload($wrong)[0], 400);
        }
        check('an image must be text', $ask(['do' => 'upload', 'image' => ['x']])[0], 400);
        check('refused pictures leave nothing behind', glob("$site/cacophony-editor/data/art/*"), []);
        [$status, $body] = $upload($photo . '<?php echo "hidden";');
        $art = json_decode($body, true)['art'] ?? '';
        check('a picture is accepted', [$status, preg_match(UPLOAD, $art)], [200, 1]);
        check('a picture that was never sent is refused', $ask(['do' => 'cover', 'id' => $id, 'art' => 'upload-' . str_repeat('0', 40)])[0], 400);
        check('it can’t be used as an album', $ask(['do' => 'release', 'release' => $art])[0], 400);
        $queue = $ids['01 Queue.mp3'];
        $cover = "$site/player/library/Turnstiles/cover.jpg";
        check('it becomes cover.jpg', $ask(['do' => 'cover', 'id' => $queue, 'art' => $art])[0] === 200 && getimagesize($cover)[2] === IMAGETYPE_JPEG);
        check('anything hidden in it is gone', str_contains((string) @file_get_contents($cover), 'hidden'), false);
        check('it goes inside a song', $ask(['do' => 'embed', 'id' => $queue, 'art' => $art])[0], 200);
        check('and the song has it', getimagesizefromstring((string) Picture::inside("$site/player/library/Turnstiles/01 Queue.mp3"))[2] ?? null, IMAGETYPE_JPEG);
        check('a FLAC album can have a cover.jpg too', $ask(['do' => 'cover', 'id' => $ids['02 Low Tide.flac'], 'art' => $art])[0], 200);

        $rescan = function (string ...$options) use ($site): array {
            $run = proc_open([PHP_BINARY, "$site/cacophony-editor/rescan.php", ...$options], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
            $output = stream_get_contents($pipes[1]);
            return [proc_close($run), $output];
        };
        check('the rescan is quiet', $rescan(), [0, '']);
        $songs = json_decode((string) @file_get_contents("$site/player/library.json"), true)['songs'] ?? [];
        check('the player gets the new title', in_array($bad, array_column($songs, 'title'), true));
        unlink("$site/player/library.json");
        $rescan();
        check('no edits, no scan', is_file("$site/player/library.json"), false);
        check('unless told to', $rescan('--always')[0] === 0 && is_file("$site/player/library.json"));
        check('undo works', json_decode($ask(['do' => 'undo', 'id' => $id])[1], true)['fields']['title'] ?? null, 'Last Stop');

        $config(['player' => "$site/nowhere"]);
        [$status, $body] = visit($port, '/');
        check('a wrong player folder is explained', $status === 500 && str_contains($body, 'tags.php'));
        unlink("$site/cacophony-editor/config.php");
        check('without config.php it is locked', visit($port, '/')[0], 403);
    } finally {
        foreach ($servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
    }
}

/** @return array{int, string, string} status, contents and type */
function visit(int $port, string $path, ?array $body = null, array $headers = []): array
{
    $curl = curl_init("http://127.0.0.1:$port$path");
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = "$name: $value";
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $lines, CURLOPT_TIMEOUT => 30]
        + ($body === null ? [] : [CURLOPT_POSTFIELDS => json_encode($body)]));
    $answer = (string) curl_exec($curl);
    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer, (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE)];
}
