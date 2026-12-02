<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/config.php';
require_once dirname(__DIR__) . '/lib/cache.php';
require_once dirname(__DIR__) . '/lib/play.php';

/**
 * Signed file stream for players that cannot send the site cookie.
 * One Range is honored so VLC can seek. Each range is not logged.
 */

$id = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
$expRaw = isset($_GET['exp']) && is_string($_GET['exp']) ? $_GET['exp'] : '';
$sig = isset($_GET['sig']) && is_string($_GET['sig']) ? $_GET['sig'] : '';
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

$fail = static function (int $status): void {
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo $status === 405 ? 'Use GET.' : 'Not found';
    exit;
};

if ($method !== 'GET' && $method !== 'HEAD') {
    $fail(405);
}
if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1 || preg_match('/^[0-9]{1,12}$/', $expRaw) !== 1) {
    $fail(404);
}
$exp = (int) $expRaw;
$now = time();
if ($exp < $now || $exp > $now + 86400 + 300) {
    $fail(404);
}
$expect = play_stream_sign($id, $exp);
if ($expect === '' || strlen($sig) !== strlen($expect) || !hash_equals($expect, $sig)) {
    $fail(404);
}

$loaded = play_load_item($id);
if ($loaded === null) {
    $fail(404);
}
$path = $loaded['path'];
$size = filesize($path);
if ($size === false || $size < 0) {
    $fail(404);
}

$fh = fopen($path, 'rb');
if ($fh === false) {
    $fail(404);
}

if (function_exists('set_time_limit')) {
    set_time_limit(0);
}
ignore_user_abort(true);
@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) {
    if (!ob_end_clean()) {
        break;
    }
}

$type = play_media_type($path);
$base = basename($path);
$base = preg_replace('/[^A-Za-z0-9._ -]/', '_', $base) ?? 'media';
if ($base === '' || $base === '.' || $base === '..') {
    $base = 'media';
}
$start = 0;
$end = $size > 0 ? $size - 1 : 0;
$code = 200;
$range = isset($_SERVER['HTTP_RANGE']) ? trim((string) $_SERVER['HTTP_RANGE']) : '';

if ($size === 0) {
    if ($range !== '') {
        header('Content-Range: bytes */0');
        http_response_code(416);
        fclose($fh);
        exit;
    }
} elseif ($range !== '') {
    if (preg_match('/^bytes=(\d*)-(\d*)$/', $range, $match) !== 1) {
        header('Content-Range: bytes */' . (string) $size);
        http_response_code(416);
        fclose($fh);
        exit;
    }
    $from = $match[1];
    $to = $match[2];
    if ($from === '' && $to === '') {
        header('Content-Range: bytes */' . (string) $size);
        http_response_code(416);
        fclose($fh);
        exit;
    }
    if ($from === '') {
        $suffix = (int) $to;
        if ($suffix < 1) {
            header('Content-Range: bytes */' . (string) $size);
            http_response_code(416);
            fclose($fh);
            exit;
        }
        if ($suffix > $size) {
            $suffix = $size;
        }
        $start = $size - $suffix;
        $end = $size - 1;
    } else {
        $start = (int) $from;
        $end = $to === '' ? $size - 1 : (int) $to;
        if ($start >= $size || $start > $end) {
            header('Content-Range: bytes */' . (string) $size);
            http_response_code(416);
            fclose($fh);
            exit;
        }
        if ($end >= $size) {
            $end = $size - 1;
        }
    }
    $code = 206;
}

$length = $size === 0 ? 0 : ($end - $start + 1);
http_response_code($code);
header('Content-Type: ' . $type);
header('Accept-Ranges: bytes');
header('Content-Length: ' . (string) $length);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="' . $base . '"');
header('Cache-Control: private, max-age=3600, no-transform');
header('X-Accel-Buffering: no');
if ($code === 206) {
    header('Content-Range: bytes ' . (string) $start . '-' . (string) $end . '/' . (string) $size);
}
if ($method === 'HEAD' || $length === 0) {
    fclose($fh);
    exit;
}
if ($start > 0) {
    fseek($fh, $start);
}
$left = $length;
$chunk = 1024 * 1024;
while ($left > 0 && !connection_aborted()) {
    $read = $left > $chunk ? $chunk : $left;
    $data = fread($fh, $read);
    if ($data === false || $data === '') {
        break;
    }
    echo $data;
    $left -= strlen($data);
    flush();
}
fclose($fh);
