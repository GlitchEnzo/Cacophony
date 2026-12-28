<?php
/**
 * Changes the ID3 tags of MP3 files. Parts of a tag that aren't being edited are kept byte for byte.
 * Needs the player's tags.php.
 */
declare(strict_types=1);

/** A problem worth showing to the person using the editor. */
final class Problem extends RuntimeException
{
}

/** What can be edited, with its frame in ID3v2.3 and 2.4. */
const FIELDS = [
    'title' => 'TIT2', 'artist' => 'TPE1', 'albumArtist' => 'TPE2', 'album' => 'TALB',
    'genre' => 'TCON', 'year' => 'TYER', 'track' => 'TRCK', 'disc' => 'TPOS',
];
/** ID3v2.2 names with their 2.3 equals. The contents are laid out the same, except for PIC. */
const OLD_FRAMES = [
    'BUF' => 'RBUF', 'CNT' => 'PCNT', 'COM' => 'COMM', 'ETC' => 'ETCO', 'GEO' => 'GEOB', 'IPL' => 'IPLS', 'MCI' => 'MCDI',
    'MLL' => 'MLLT', 'PIC' => 'APIC', 'POP' => 'POPM', 'REV' => 'RVRB', 'SLT' => 'SYLT', 'STC' => 'SYTC', 'TAL' => 'TALB',
    'TBP' => 'TBPM', 'TCM' => 'TCOM', 'TCO' => 'TCON', 'TCP' => 'TCMP', 'TCR' => 'TCOP', 'TDA' => 'TDAT', 'TDY' => 'TDLY',
    'TEN' => 'TENC', 'TFT' => 'TFLT', 'TIM' => 'TIME', 'TKE' => 'TKEY', 'TLA' => 'TLAN', 'TLE' => 'TLEN', 'TMT' => 'TMED',
    'TOA' => 'TOPE', 'TOF' => 'TOFN', 'TOL' => 'TOLY', 'TOR' => 'TORY', 'TOT' => 'TOAL', 'TP1' => 'TPE1', 'TP2' => 'TPE2',
    'TP3' => 'TPE3', 'TP4' => 'TPE4', 'TPA' => 'TPOS', 'TPB' => 'TPUB', 'TRC' => 'TSRC', 'TRD' => 'TRDA', 'TRK' => 'TRCK',
    'TS2' => 'TSO2', 'TSA' => 'TSOA', 'TSC' => 'TSOC', 'TSI' => 'TSIZ', 'TSP' => 'TSOP', 'TSS' => 'TSSE', 'TST' => 'TSOT',
    'TT1' => 'TIT1', 'TT2' => 'TIT2', 'TT3' => 'TIT3', 'TXT' => 'TEXT', 'TXX' => 'TXXX', 'TYE' => 'TYER', 'UFI' => 'UFID',
    'ULT' => 'USLT', 'WAF' => 'WOAF', 'WAR' => 'WOAR', 'WAS' => 'WOAS', 'WCM' => 'WCOM', 'WCP' => 'WCOP', 'WPB' => 'WPUB',
    'WXX' => 'WXXX',
];
/** Room left in a new tag, so that later edits needn't change the file's size. */
const SPARE = 2048;

final class Id3
{
    /** The version to write: 3 or 4. */
    public int $version = 3;
    /** @var array<int, array{id: string, flags: int, data: string}> */
    public array $frames = [];
    /** Bytes taken by the tag at the start of the file, or 0 without one. */
    public int $length = 0;
    /** The 128-byte ID3v1 tag at the end, or '' without one. */
    public string $old = '';

    public static function read(string $path): self
    {
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new Problem('The file could not be opened.');
        }
        try {
            $tag = new self();
            $size = fstat($file)['size'];
            $header = (string) fread($file, 10);
            if (str_starts_with($header, 'ID3') && strlen($header) === 10) {
                $tag->parse($file, $header, $size);
            }
            fseek($file, $tag->length);
            $start = (string) fread($file, 12);
            if (str_starts_with($start, 'fLaC') || str_starts_with($start, 'OggS') || str_starts_with($start, 'RIFF')
                || substr($start, 4, 4) === 'ftyp' || str_starts_with($start, 'ID3')
                || mp3_find_frame($file, $tag->length, $size) === null) {
                throw new Problem('This doesn’t look like an ordinary MP3, so it can’t be edited safely.');
            }
            if ($size - $tag->length > 128) {
                fseek($file, -128, SEEK_END);
                $end = (string) fread($file, 128);
                $tag->old = str_starts_with($end, 'TAG') ? $end : '';
            }
            return $tag;
        } finally {
            fclose($file);
        }
    }

    private function parse($file, string $header, int $fileSize): void
    {
        $major = ord($header[3]);
        $flags = ord($header[5]);
        $size = syncsafe(substr($header, 6, 4));
        $this->length = 10 + $size + ($major === 4 && $flags & 0x10 ? 10 : 0);
        if ($major < 2 || $major > 4 || $this->length > $fileSize || $size > LARGEST_TAG || ($major === 2 && $flags & 0x40)) {
            throw new Problem('This file has a damaged or unusual tag, so it can’t be edited safely.');
        }
        $data = take($file, $size);
        if ($flags & 0x80 && $major < 4) {
            $data = str_replace("\xFF\x00", "\xFF", $data);
        }
        $at = 0;
        if ($flags & 0x40) {
            // The extended header only holds a checksum and hints, which wouldn't be right after an edit.
            $at = $major === 4 ? syncsafe(substr($data, 0, 4)) : 4 + big_endian(substr($data, 0, 4));
        }
        $this->version = $major === 4 ? 4 : 3;
        $head = $major === 2 ? 6 : 10;
        while ($at + $head <= strlen($data) && $data[$at] !== "\0") {
            $id = substr($data, $at, $major === 2 ? 3 : 4);
            $length = $major === 2 ? big_endian(substr($data, $at + 3, 3)) : self::frame_length($data, $at, $major);
            if (!self::is_name($id) || $length === null || $at + $head + $length > strlen($data)) {
                throw new Problem('This file has a damaged tag, so it can’t be edited safely.');
            }
            $body = substr($data, $at + $head, $length);
            $frameFlags = $major === 2 ? 0 : big_endian(substr($data, $at + 8, 2));
            if ($major === 4 && ($flags & 0x80 || $frameFlags & 0x02)) {
                $body = str_replace("\xFF\x00", "\xFF", $body);
                $frameFlags &= ~0x02;
            }
            if ($major === 2) {
                if (!isset(OLD_FRAMES[$id])) {
                    throw new Problem("This file has an old kind of tag with a part ($id) that would be lost, so it wasn’t changed.");
                }
                $body = $id === 'PIC' ? self::new_picture($body) : $body;
                $id = OLD_FRAMES[$id];
            }
            $this->frames[] = ['id' => $id, 'flags' => $frameFlags, 'data' => $body];
            $at += $head + $length;
        }
    }

    private static function is_name(string $id): bool
    {
        // Some programs leave a space at the end of a name from ID3v2.2.
        return preg_match('/^[A-Z][A-Z0-9]{2}[A-Z0-9 ]?$/D', $id) === 1;
    }

    /** Old versions of iTunes wrote 2.4 lengths the 2.3 way, so take whichever leads to another frame. */
    private static function frame_length(string $data, int $at, int $major): ?int
    {
        $bytes = substr($data, $at + 4, 4);
        $plain = big_endian($bytes);
        if ($major === 3) {
            return $plain;
        }
        $fits = function (int $length) use ($data, $at): bool {
            $next = $at + 10 + $length;
            return $next === strlen($data) || ($next < strlen($data)
                && ($data[$next] === "\0" || self::is_name(substr($data, $next, 4))));
        };
        $isSyncsafe = ($plain & 0x80808080) === 0;
        if ($isSyncsafe && $fits(syncsafe($bytes))) {
            return syncsafe($bytes);
        }
        return $fits($plain) ? $plain : null;
    }

    /** ID3v2.2 pictures give a three-letter format instead of a type such as image/png. */
    private static function new_picture(string $data): string
    {
        $format = strtoupper(substr($data, 1, 3));
        $type = ['JPG' => 'image/jpeg', 'PNG' => 'image/png'][$format] ?? $format;
        return substr($data, 0, 1) . $type . "\0" . substr($data, 4);
    }

    /** @return array<string, string> every field, blank if it isn't set */
    public function fields(): array
    {
        $file = fopen('php://memory', 'w+b');
        fwrite($file, str_pad($this->old, 128, "\0", STR_PAD_LEFT));
        $old = clean(id3v1_tags($file));
        fclose($file);
        if ($this->old !== '') {
            $old['year'] = trim(substr($this->old, 93, 4), "\0 ");
        }
        $fields = [];
        foreach (FIELDS as $field => $id) {
            // An ID3v1 tag fills the gaps, as it does in the scan.
            $value = $this->text($field);
            $fields[$field] = $value !== '' ? $value : (string) ($old[$field] ?? '');
        }
        return $fields;
    }

    private function text(string $field): string
    {
        foreach ($this->frames as $frame) {
            if (!in_array($frame['id'], $this->ids($field), true)) {
                continue;
            }
            if ($this->is_packed($frame)) {
                continue;
            }
            $value = implode('; ', self::texts($this->contents($frame)));
            if ($field === 'genre') {
                $value = clean(['genre' => $value])['genre'] ?? '';
            } elseif ($field === 'year') {
                $value = substr($value, 0, 4);
            }
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /** 2.4 replaced TYER with TDRC, but files often have the wrong one, or both. */
    private function ids(string $field): array
    {
        return $field === 'year' ? ($this->version === 4 ? ['TDRC', 'TYER'] : ['TYER', 'TDRC']) : [FIELDS[$field]];
    }

    /** Whether a frame is compressed or encrypted. */
    private function is_packed(array $frame): bool
    {
        return (bool) ($frame['flags'] & ($this->version === 4 ? 0x0C : 0xC0));
    }

    /** A frame's data without the extras that its flags add in front. */
    private function contents(array $frame): string
    {
        $extra = $this->version === 4
            ? ($frame['flags'] & 0x40 ? 1 : 0) + ($frame['flags'] & 0x01 ? 4 : 0)
            : ($frame['flags'] & 0x20 ? 1 : 0);
        return substr($frame['data'], $extra);
    }

    /** @return string[] a text frame's values */
    private static function texts(string $data): array
    {
        if ($data === '') {
            return [];
        }
        $text = substr($data, 1);
        $text = match (ord($data[0])) {
            1 => str_starts_with($text, "\xFE\xFF")
                ? mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE')
                : mb_convert_encoding(str_starts_with($text, "\xFF\xFE") ? substr($text, 2) : $text, 'UTF-8', 'UTF-16LE'),
            2 => mb_convert_encoding($text, 'UTF-8', 'UTF-16BE'),
            3 => mb_scrub($text, 'UTF-8'),
            default => mb_convert_encoding($text, 'UTF-8', 'Windows-1252'),
        };
        $values = array_map(fn($v) => trim(preg_replace('/^\x{FEFF}/u', '', $v)), explode("\0", $text)); // each may have a byte order mark
        return array_values(array_filter($values, fn($v) => $v !== ''));
    }

    /** @param array<string, string> $changes only the fields to change; a blank one is removed */
    public function change(array $changes): void
    {
        $wanted = $changes + $this->fields();
        foreach (FIELDS as $field => $id) {
            if ($wanted[$field] === $this->text($field)) {
                continue;
            }
            $ids = $this->ids($field);
            $this->put($ids, $wanted[$field] === '' ? null : [
                'id' => $ids[0], 'flags' => 0, 'data' => $this->encode($wanted[$field]),
            ]);
        }
        if ($this->old !== '') {
            $this->old = self::old_tag($this->old, $wanted);
        }
    }

    /** Replaces the frames with any of these names, keeping the first one's place. */
    private function put(array $ids, ?array $new, ?callable $only = null): void
    {
        $kept = [];
        foreach ($this->frames as $frame) {
            if (!in_array($frame['id'], $ids, true) || ($only && !$only($frame))) {
                $kept[] = $frame;
            } elseif ($new) {
                $kept[] = $new;
                $new = null;
            }
        }
        if ($new) {
            $kept[] = $new;
        }
        $this->frames = $kept;
    }

    private function encode(string $text): string
    {
        if (!preg_match('/[^\x20-\x7E]/', $text)) {
            return "\0" . $text;
        }
        // 2.3 has no UTF-8.
        return $this->version === 4 ? "\x03" . $text : "\x01\xFF\xFE" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    }

    private static function old_tag(string $tag, array $fields): string
    {
        $fixed = fn(string $text, int $length) => str_pad(
            substr(mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), 0, $length), $length, "\0"
        );
        $tag = substr_replace($tag, $fixed($fields['title'], 30) . $fixed($fields['artist'], 30) . $fixed($fields['album'], 30)
            . $fixed($fields['year'], 4), 3, 94);
        $track = min(255, (int) $fields['track']);
        // Without a zero before it, the last byte is part of the comment.
        if ($track || $tag[125] === "\0") {
            $tag = substr_replace($tag, "\0" . chr($track), 125, 2);
        }
        $genre = array_search(strtolower($fields['genre']), array_map('strtolower', GENRES), true);
        $tag[127] = chr($genre === false ? 255 : $genre);
        return $tag;
    }

    /** The picture inside the file, preferring the front cover. */
    public function picture(): ?string
    {
        $best = null;
        foreach ($this->frames as $frame) {
            if ($frame['id'] !== 'APIC' || $this->is_packed($frame)) {
                continue;
            }
            [$kind, $image] = self::split_picture($this->contents($frame));
            if ($image !== '' && ($best === null || $kind === 3)) {
                $best = $image;
                if ($kind === 3) {
                    break;
                }
            }
        }
        return $best;
    }

    /** @return array{int, string} the kind of picture, such as 3 for the front cover, and the image */
    private static function split_picture(string $data): array
    {
        $at = strpos($data, "\0", 1);
        if ($at === false || $at + 2 >= strlen($data)) {
            return [0, ''];
        }
        $kind = ord($data[$at + 1]);
        $at += 2;
        if (in_array(ord($data[0]), [1, 2], true)) {
            while ($at < strlen($data) && substr($data, $at, 2) !== "\0\0") {
                $at += 2;
            }
            return [$kind, substr($data, $at + 2)];
        }
        $end = strpos($data, "\0", $at);
        return [$kind, $end === false ? '' : substr($data, $end + 1)];
    }

    /** Sets the front cover. Pictures of other things, such as the back, stay. */
    public function set_cover(string $jpeg): void
    {
        $new = ['id' => 'APIC', 'flags' => 0, 'data' => "\0image/jpeg\0\x03\0" . $jpeg];
        // Many programs call the only picture "other" rather than the front cover.
        $this->put(['APIC'], $new, fn($frame) => !$this->is_packed($frame)
            && in_array(self::split_picture($this->contents($frame))[0], [0, 3], true));
    }

    /** The whole tag, the same length as the one it replaces if it fits. */
    public function bytes(): string
    {
        $body = '';
        foreach ($this->frames as $frame) {
            $length = strlen($frame['data']);
            if ($length === 0) {
                continue; // not allowed, and nothing would be lost
            }
            $body .= $frame['id'] . ($this->version === 4 ? self::to_syncsafe($length) : pack('N', $length))
                . pack('n', $frame['flags']) . $frame['data'];
        }
        $room = $this->length - 10;
        $size = strlen($body) <= $room ? $room : strlen($body) + SPARE;
        if ($size > LARGEST_TAG) {
            throw new Problem('The tag would be too large.');
        }
        return 'ID3' . chr($this->version) . "\0\0" . self::to_syncsafe($size) . str_pad($body, $size, "\0");
    }

    private static function to_syncsafe(int $n): string
    {
        return chr($n >> 21 & 0x7F) . chr($n >> 14 & 0x7F) . chr($n >> 7 & 0x7F) . chr($n & 0x7F);
    }
}

/**
 * Swaps the tags around the audio. The new file is written and checked before it takes the old one's
 * place, so a full disk or a crash can't damage the music.
 *
 * @param int $length    bytes the current tag takes at the start
 * @param int $oldLength bytes the current ID3v1 tag takes at the end
 */
function replace_tags(string $path, int $length, int $oldLength, string $start, string $end): void
{
    clearstatcache(true, $path);
    $before = stat($path);
    $audio = $before['size'] - $length - $oldLength;
    // Names starting with a dot are skipped by the scan.
    $temporary = dirname($path) . '/.tag-editor-' . bin2hex(random_bytes(8)) . '.tmp';
    $from = fopen($path, 'rb');
    $to = @fopen($temporary, 'x+b');
    if ($from === false || $to === false) {
        throw new Problem('Couldn’t write to the song’s folder. Check its permissions and free space.');
    }
    try {
        fseek($from, $length);
        $written = fwrite($to, $start) === strlen($start)
            && stream_copy_to_stream($from, $to, $audio) === $audio
            && ($end === '' || fwrite($to, $end) === strlen($end))
            && fflush($to) && fsync($to);
        if (!$written) {
            throw new Problem('Couldn’t write the changed song, so the original was kept. The disk may be full.');
        }
        if (audio_hash($from, $length, $audio) !== audio_hash($to, strlen($start), $audio)
            || fstat($to)['size'] !== strlen($start) + $audio + strlen($end)) {
            throw new Problem('The changed song didn’t match the original audio, so the original was kept.');
        }
        fclose($to);
        fclose($from);
        chmod($temporary, $before['mode'] & 0777);
        clearstatcache(true, $path);
        $now = stat($path);
        if ($now['size'] !== $before['size'] || $now['mtime'] !== $before['mtime']) {
            throw new Problem('Something else changed the song at the same moment, so nothing was saved. Try again.');
        }
        if (!rename($temporary, $path)) {
            throw new Problem('Couldn’t replace the song, so the original was kept.');
        }
        clearstatcache(true, $path);
    } finally {
        foreach ([$from, $to] as $file) {
            if (is_resource($file)) {
                fclose($file);
            }
        }
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function audio_hash($file, int $from, int $length): string
{
    fseek($file, $from);
    $hash = hash_init('sha256');
    if (hash_update_stream($hash, $file, $length) !== $length) {
        return bin2hex(random_bytes(32)); // too short, so it must not match anything
    }
    return hash_final($hash);
}
