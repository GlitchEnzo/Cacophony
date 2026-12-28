<?php
/**
 * Runs the editor on this computer, standing in for Apache's password check:
 *
 *   php -S localhost:8090 -t editor/web editor/tests/router.php
 *
 * Never upload this file. It refuses to work on a real web server.
 */
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit;
}
$name = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($name, ['/editor.js', '/match.js', '/editor.css'], true)) {
    return false;
}
// The tests leave these out to check that the editor stays shut.
if (getenv('EDITOR_LOCKED') === false) {
    $_SERVER['REMOTE_USER'] = getenv('EDITOR_USER') ?: 'me';
    $_SERVER['HTTPS'] = 'on';
}
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
