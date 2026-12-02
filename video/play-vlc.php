<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/config.php';
require_once dirname(__DIR__) . '/lib/cache.php';
require_once dirname(__DIR__) . '/lib/play.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/**
 * @param array{ok: bool, error?: string, message?: string, url?: string} $payload
 */
function vlc_play_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo $json === false ? '{"ok":false,"error":"Could not encode the response."}' : $json;
    exit;
}

function vlc_play_fail(string $message, string $label, string $id, string $reason, int $status = 200): void
{
    if (function_exists('app_log')) {
        $text = $label !== ''
            ? 'Could not open “' . $label . '” in VLC.'
            : 'Could not open the title in VLC.';
        app_log('vlc', $text, ['id' => $id, 'reason' => $reason], 'warn');
    }
    vlc_play_json(['ok' => false, 'error' => $message], $status);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    vlc_play_json(['ok' => false, 'error' => 'Use POST.'], 405);
}

$id = isset($_POST['id']) && is_string($_POST['id']) ? $_POST['id'] : '';
if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
    vlc_play_fail('That title was not found.', '', $id, 'id', 404);
}
if (!play_request_is_ios()) {
    vlc_play_fail('Play in VLC is available on iPhone and iPad.', '', $id, 'ios', 404);
}

$record = play_find_record($id);
$label = is_array($record) ? play_item_label($record['item']) : '';
$loaded = play_load_item($id);
if ($loaded === null) {
    vlc_play_fail($record === null ? 'That title was not found.' : 'This item has no file to play.', $label, $id, 'file', $record === null ? 404 : 200);
}
$http = play_stream_url($id);
$callback = play_vlc_callback($http);
if ($callback === '') {
    vlc_play_fail('Play in VLC could not be opened.', $label, $id, 'url');
}

if (function_exists('catalog_mark_watched')) {
    catalog_mark_watched($loaded['catalog'], $id, $label);
}
if (function_exists('app_log')) {
    $text = $label !== '' ? 'Opened “' . $label . '” in VLC.' : 'Opened a title in VLC.';
    app_log('vlc', $text, ['id' => $id]);
}
vlc_play_json(['ok' => true, 'url' => $callback, 'message' => 'Opening VLC.']);
