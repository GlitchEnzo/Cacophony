<?php
/** Finds song details in MusicBrainz and pictures in the Cover Art Archive. */
declare(strict_types=1);

const MBID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';
/** The name given to a picture that came from the person using the editor. */
const UPLOAD = '/^upload-[0-9a-f]{40}$/D';
const LARGEST_DOWNLOAD = 20 * 1024 * 1024;
/** How many seconds to keep trying while MusicBrainz is busy. */
const PATIENCE = 30;
/** The longest side of a downloaded cover, in pixels. */
const COVER_SIZE = 1200;

final class Lookup
{
    public function __construct(private string $contact, private string $data)
    {
    }

    /** @return array<int, array> albums that match, best first */
    public function albums(string $album, string $artist): array
    {
        $found = $this->search('release', self::terms(['release' => $album, 'artist' => $artist]));
        $albums = [];
        foreach ($found['releases'] ?? [] as $release) {
            $albums[] = self::album($release);
        }
        return $albums;
    }

    /** @return array<int, array> albums that hold a matching song, best first */
    public function songs(string $title, string $artist): array
    {
        $found = $this->search('recording', self::terms(['recording' => $title, 'artist' => $artist]));
        $albums = [];
        foreach ($found['recordings'] ?? [] as $recording) {
            foreach (array_slice($recording['releases'] ?? [], 0, 5) as $release) {
                $albums[$release['id']] ??= ['song' => $recording['title'] ?? '',
                    'artist' => self::credit($recording) ?: self::credit($release)] + self::album($release);
            }
        }
        return array_slice(array_values($albums), 0, 20);
    }

    private static function album(array $release): array
    {
        return [
            'release' => $release['id'],
            'album' => $release['title'] ?? '',
            'artist' => self::credit($release),
            'date' => $release['date'] ?? '',
            'country' => $release['country'] ?? '',
            'format' => $release['media'][0]['format'] ?? '',
            'tracks' => $release['track-count'] ?? null,
            'note' => $release['disambiguation'] ?? '',
        ];
    }

    /** One album's details and track list. */
    public function release(string $id): array
    {
        $release = $this->ask("release/$id", ['inc' => 'recordings artist-credits release-groups genres']);
        $group = $release['release-group'] ?? [];
        $genres = ($group['genres'] ?? []) ?: ($release['genres'] ?? []);
        usort($genres, fn($a, $b) => $b['count'] <=> $a['count']);
        $tracks = [];
        $discs = count($release['media'] ?? []);
        foreach ($release['media'] ?? [] as $disc) {
            foreach ($disc['tracks'] ?? [] as $track) {
                $tracks[] = [
                    'title' => $track['title'] ?? '',
                    'artist' => self::credit($track) ?: self::credit($release),
                    'track' => (int) $track['position'],
                    'of' => (int) $disc['track-count'],
                    'disc' => (int) $disc['position'],
                    'seconds' => isset($track['length']) ? $track['length'] / 1000 : null,
                ];
            }
        }
        return [
            'release' => $id,
            'album' => $release['title'] ?? '',
            'albumArtist' => self::credit($release),
            // When the album first came out, rather than this copy of it.
            'year' => substr(($group['first-release-date'] ?? '') ?: ($release['date'] ?? ''), 0, 4),
            'genres' => array_slice(array_column($genres, 'name'), 0, 3),
            'discs' => $discs,
            'tracks' => $tracks,
        ];
    }

    private static function credit(array $of): string
    {
        $text = '';
        foreach ($of['artist-credit'] ?? [] as $part) {
            $text .= ($part['name'] ?? '') . ($part['joinphrase'] ?? '');
        }
        return $text;
    }

    private static function terms(array $terms): string
    {
        $query = [];
        foreach ($terms as $field => $text) {
            // Quotes and backslashes are the only special characters inside quotes.
            if ($text !== '') {
                $query[] = $field . ':"' . addcslashes($text, '"\\') . '"';
            }
        }
        if (!$query) {
            throw new Problem('Type something to look up.');
        }
        return implode(' AND ', $query);
    }

    private function search(string $kind, string $query): array
    {
        return $this->ask($kind, ['query' => $query, 'limit' => 12]);
    }

    private function ask(string $what, array $options): array
    {
        if ($this->contact === '') {
            throw new Problem('Fill in “contact” in config.php before looking things up. MusicBrainz requires it.');
        }
        $url = "https://musicbrainz.org/ws/2/$what?" . http_build_query($options + ['fmt' => 'json']);
        // At busy times it turns most requests away and asks for another try a second later.
        $until = microtime(true) + PATIENCE;
        do {
            $this->take_turn();
            [$status, $body] = $this->download($url);
        } while ($status === 503 && microtime(true) < $until);
        $data = $status === 200 ? json_decode($body, true) : null;
        if (!is_array($data)) {
            throw new Problem($status === 503 ? 'MusicBrainz is busy. Try again in a minute.' : "MusicBrainz couldn’t answer (error $status).");
        }
        return $data;
    }

    /** MusicBrainz allows one request a second. */
    private function take_turn(): void
    {
        $file = fopen("$this->data/last-lookup", 'c+');
        flock($file, LOCK_EX);
        $wait = (float) stream_get_contents($file) + 1.1 - microtime(true);
        if ($wait > 0) {
            usleep((int) (min($wait, 1.1) * 1e6));
        }
        ftruncate($file, 0);
        rewind($file);
        fwrite($file, sprintf('%.3F', microtime(true)));
        fclose($file);
    }

    /**
     * Takes in a picture from the person using the editor, and returns the name to ask for it by.
     * What was sent is never stored. Only a picture drawn again from it is.
     */
    public function keep(string $image): string
    {
        $jpeg = resize($image, COVER_SIZE) ?? throw new Problem('That isn’t a picture that can be used. Try a JPG or PNG.');
        $name = 'upload-' . sha1($jpeg);
        write_whole("$this->data/art/$name.jpg", $jpeg);
        return $name;
    }

    /** The picture as a new JPEG. It's kept for a while, because each song of an album asks for it. */
    public function cover(string $name): string
    {
        $file = "$this->data/art/$name.jpg";
        foreach (glob("$this->data/art/*.jpg") ?: [] as $old) {
            if (filemtime($old) < time() - 86400) {
                unlink($old);
            }
        }
        if (is_file($file)) {
            return (string) file_get_contents($file);
        }
        if (preg_match(UPLOAD, $name)) {
            throw new Problem('That picture is no longer here. Choose it again.');
        }
        [$status, $image] = $this->download("https://coverartarchive.org/release/$name/front-1200");
        if ($status === 404) {
            throw new Problem('The Cover Art Archive has no front cover for that album. Try another copy of it.');
        }
        // What was downloaded is never stored. Only a picture drawn again from it is.
        $jpeg = $status === 200 ? resize($image, COVER_SIZE) : null;
        if ($jpeg === null) {
            throw new Problem('Couldn’t download that cover. Try again, or choose another.');
        }
        write_whole($file, $jpeg);
        return $jpeg;
    }

    /** @return array{int, string} the status and contents */
    private function download(string $url): array
    {
        if (!function_exists('curl_init')) {
            throw new Problem('Lookups need PHP’s curl extension.');
        }
        for ($hops = 0; $hops < 5; $hops++) {
            if (!self::is_allowed($url)) {
                throw new Problem('The lookup was sent to an unexpected website, so it was stopped.');
            }
            $body = '';
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false, // so that each address is checked
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_USERAGENT => "CacophonyTagEditor/1.0 ( $this->contact )",
                CURLOPT_WRITEFUNCTION => function ($curl, string $part) use (&$body): int {
                    $body .= $part;
                    return strlen($body) > LARGEST_DOWNLOAD ? 0 : strlen($part);
                },
            ]);
            $isDone = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $next = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            if ($isDone === false) {
                error_log('Tag editor lookup: ' . curl_error($curl));
                throw new Problem('Couldn’t reach ' . parse_url($url, PHP_URL_HOST) . '. Try again.');
            }
            if ($status < 300 || $status >= 400 || !$next) {
                return [$status, $body];
            }
            $url = preg_replace('/^http:/', 'https:', $next);
        }
        throw new Problem('The lookup was redirected too many times.');
    }

    public static function is_allowed(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !isset($parts['port']) && !isset($parts['user'])
            && preg_match('/^(musicbrainz\.org|coverartarchive\.org|([a-z0-9-]+\.)*archive\.org)$/D', $parts['host'] ?? '') === 1;
    }
}

/** A smaller JPEG, or null if this isn't a picture that can be opened. */
function resize(string $image, int $size): ?string
{
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
        throw new Problem('Pictures need PHP’s GD extension.');
    }
    $info = @getimagesizefromstring($image);
    if (!$info || $info[0] * $info[1] > MOST_PIXELS || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
        return null;
    }
    return shrink($image, $size, 88);
}
