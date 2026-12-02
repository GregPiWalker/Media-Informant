<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/config.php';
require_once dirname(__DIR__) . '/lib/cache.php';
require_once dirname(__DIR__) . '/lib/settings.php';
require dirname(__DIR__) . '/lib/scanner.php';
require dirname(__DIR__) . '/lib/tools.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required.']);
    exit;
}

cache_init();
$raw = file_get_contents('php://input');
$data = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($data)) {
    $data = $_POST;
}

$src = (string) ($data['src'] ?? '');
$rel = (string) ($data['file'] ?? '');
$relNorm = tools_normalize_rel($rel);

$refuse = static function (string $reason, string $path) use ($src): void {
    if (function_exists('app_log')) {
        $label = $path !== '' ? '“' . $path . '”' : 'that file';
        app_log('tools', 'Trash ' . $label . ' did not run. ' . $reason, [
            'src' => $src,
            'path' => $path,
        ], 'warn');
    }
    echo json_encode(['ok' => false, 'error' => $reason], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

$source = tools_source_by_id($src);
if ($source === null) {
    http_response_code(400);
    $refuse('Unknown source.', '');
}
if (empty($source['present'])) {
    $refuse('That source is absent.', $relNorm ?? '');
}
if ($relNorm === null || $relNorm === '') {
    $refuse('That file is not in the source.', '');
}

$abs = tools_resolve_file((string) $source['path'], $relNorm);
if ($abs === null) {
    $refuse('That file is not in the source.', $relNorm);
}

$lock = function_exists('scan_lock_open') ? scan_lock_open() : false;
if (function_exists('scan_lock_try') && !scan_lock_try($lock)) {
    if (is_resource($lock)) {
        fclose($lock);
    }
    $refuse('A scan is running. Wait until it finishes.', $relNorm);
}

$catalog = false;
try {
    $result = tools_delete_to_recycle($abs);
    if (!empty($result['ok']) && function_exists('catalog_store_drop_file')) {
        $catalog = catalog_store_drop_file((string) $source['catalog'], (string) $source['path'], $relNorm);
    }
} finally {
    if (function_exists('scan_lock_release')) {
        scan_lock_release($lock);
    } elseif (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

if (empty($result['ok'])) {
    $refuse((string) ($result['error'] ?? 'Could not trash that file.'), $relNorm);
}
if (function_exists('app_log')) {
    $sourcePath = (string) ($source['path'] ?? '');
    $from = $sourcePath !== '' ? ' from “' . $sourcePath . '”' : '';
    $message = 'Trashed “' . $relNorm . '”' . $from . ' into #recycle.';
    $level = 'info';
    if ($catalog === null) {
        $message = 'Trashed “' . $relNorm . '”' . $from . ' into #recycle, but the catalog record could not be removed.';
        $level = 'warn';
    }
    app_log('tools', $message, [
        'src' => $src,
        'source' => $sourcePath,
        'path' => $relNorm,
        'catalog' => $catalog === true,
    ], $level);
}

echo json_encode([
    'ok' => true,
    'catalog' => $catalog === true,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
