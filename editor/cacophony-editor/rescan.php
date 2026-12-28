<?php
/**
 * Updates the player after songs were edited. Run it every few minutes with a cron job:
 *
 *   php rescan.php            scans only if something was edited
 *   php rescan.php --always   scans anyway, such as after uploading music
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(403);
    exit;
}
$config = require __DIR__ . '/config.php';
$marker = __DIR__ . '/data/rescan-needed';
if (!is_file($marker) && !in_array('--always', $argv, true)) {
    exit;
}
if (!is_dir(dirname($marker))) {
    mkdir(dirname($marker), 0700);
}
$lock = fopen(__DIR__ . '/data/scan-lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit; // the last scan is still going, and the marker stays for next time
}
// Removed first, so that an edit during the scan asks for another.
if (is_file($marker)) {
    unlink($marker);
}
$scan = proc_open([PHP_BINARY, $config['player'] . '/scan.php', ...$config['folders']], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
$output = $scan ? stream_get_contents($pipes[1]) : 'The scan couldn’t be started.';
if (!$scan || proc_close($scan) !== 0) {
    touch($marker);
    fwrite(STDERR, $output);
    exit(1);
}
// Cron emails whatever is printed, so say nothing when all is well.
if (in_array('--always', $argv, true)) {
    echo $output;
}
