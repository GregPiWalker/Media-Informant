<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/config.php';
require_once dirname(__DIR__) . '/lib/cache.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/**
 * @param array{ok: bool, message?: string, path?: string} $payload
 */
function share_path_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo $json === false ? '{"ok":false,"message":"Could not copy the file-share path."}' : $json;
    exit;
}

function share_path_message(string $reason): string
{
    return match ($reason) {
        'smb', 'source' => 'No file-share path is configured for this source.',
        'clipboard' => 'The file-share path could not be copied.',
        'id' => 'That title was not found.',
        default => 'This item has no file to share.',
    };
}

function share_path_log(string $label, string $id, string $reason, bool $ok): void
{
    if (!function_exists('app_log')) {
        return;
    }
    $named = $label !== '' ? '“' . $label . '”' : 'a title';
    if ($ok) {
        app_log('share', 'Copied the file-share path for ' . $named . '.', ['id' => $id]);
        return;
    }
    app_log(
        'share',
        'Could not copy a file-share path for ' . $named . '. ' . share_path_message($reason),
        ['id' => $id, 'reason' => $reason],
        'warn'
    );
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    share_path_json(['ok' => false, 'message' => 'Use POST.'], 405);
}

$id = isset($_POST['id']) && is_string($_POST['id']) ? $_POST['id'] : '';
$outcome = isset($_POST['outcome']) && is_string($_POST['outcome']) ? $_POST['outcome'] : '';
if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
    share_path_log('', $id, 'id', false);
    share_path_json(['ok' => false, 'message' => share_path_message('id')], 404);
}

$record = function_exists('play_find_record') ? play_find_record($id) : null;
if (!is_array($record)) {
    share_path_log('', $id, 'id', false);
    share_path_json(['ok' => false, 'message' => share_path_message('id')], 404);
}

$item = $record['item'];
$label = function_exists('play_item_label') ? play_item_label($item) : '';
$built = source_share_path($item);

if ($outcome === 'copied') {
    if (!$built['ok']) {
        share_path_log($label, $id, $built['reason'], false);
        share_path_json(['ok' => false, 'message' => share_path_message($built['reason'])]);
    }
    share_path_log($label, $id, '', true);
    share_path_json(['ok' => true, 'message' => 'Copied the file-share path.']);
}

if ($outcome === 'clipboard') {
    $reason = $built['ok'] ? 'clipboard' : $built['reason'];
    share_path_log($label, $id, $reason, false);
    share_path_json(['ok' => false, 'message' => share_path_message($reason)]);
}

if (!$built['ok']) {
    share_path_log($label, $id, $built['reason'], false);
    share_path_json(['ok' => false, 'message' => share_path_message($built['reason'])]);
}

share_path_json(['ok' => true, 'path' => $built['path']]);
