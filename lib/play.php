<?php
declare(strict_types=1);

require_once __DIR__ . '/kodi.php';

/**
 * Playback engines for the current request.
 * Add a future player, such as Infuse, as another row. Detail buttons and the
 * list menu are built from this list. Give the new id a launcher in app.js
 * (a POST that returns {url} or {message} is enough) and play_engine_url().
 *
 * client "ios" stays in the markup and is shown only when the page is iOS.
 * iPadOS Safari often sends a Macintosh user agent, so the head script also
 * sets data-ios when the Mac token has a touch screen.
 *
 * @return list<array{id: string, label: string, available: bool, client: string}>
 */
function play_engines(): array
{
    return [
        [
            'id' => 'kodi',
            'label' => function_exists('kodi_play_label') ? kodi_play_label() : 'Play on Kodi',
            'available' => function_exists('kodi_enabled') && kodi_enabled(),
            'client' => 'any',
        ],
        [
            'id' => 'vlc',
            'label' => 'Play in VLC',
            'available' => play_client_is_ios(),
            'client' => 'ios',
        ],
    ];
}

function play_client_is_ios(): bool
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return preg_match('/iPhone|iPad|iPod/i', $ua) === 1;
}

/**
 * iPhone, iPad, and iPod user agents, plus an iPad page that posted ios=1.
 * VLC on the device fetches the file itself and does not use this check.
 */
function play_request_is_ios(): bool
{
    if (play_client_is_ios()) {
        return true;
    }
    $posted = isset($_POST['ios']) && (string) $_POST['ios'] === '1';
    if (!$posted) {
        return false;
    }
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return preg_match('/Macintosh/i', $ua) === 1;
}

function play_default_preference(): string
{
    $value = function_exists('settings_get') ? (settings_get()['play_default'] ?? 'auto') : 'auto';
    return function_exists('settings_play_default_value') ? settings_play_default_value($value) : 'auto';
}

function play_default_id(): string
{
    $available = [];
    foreach (play_engines() as $engine) {
        if (!empty($engine['available'])) {
            $available[(string) $engine['id']] = true;
        }
    }
    $prefer = play_default_preference();
    $pick = static function (string $id) use ($available): string {
        return isset($available[$id]) ? $id : '';
    };
    if ($prefer === 'vlc') {
        $vlc = $pick('vlc');
        return $vlc !== '' ? $vlc : $pick('kodi');
    }
    if ($prefer === 'kodi') {
        $kodi = $pick('kodi');
        return $kodi !== '' ? $kodi : $pick('vlc');
    }
    $kodi = $pick('kodi');
    return $kodi !== '' ? $kodi : $pick('vlc');
}

/**
 * Engines written into the page. An iOS-only engine stays in the markup so
 * an iPad can reveal it after the touch-screen check.
 *
 * @return list<array{id: string, label: string, available: bool, client: string}>
 */
function play_markup_engines(): array
{
    $out = [];
    foreach (play_engines() as $engine) {
        $client = (string) ($engine['client'] ?? 'any');
        if (!empty($engine['available']) || $client === 'ios') {
            $out[] = $engine;
        }
    }
    return $out;
}

function play_engine_url(string $id): string
{
    if (!function_exists('app_href')) {
        return '';
    }
    if ($id === 'kodi') {
        return app_href('video/play-kodi.php');
    }
    if ($id === 'vlc') {
        return app_href('video/play-vlc.php');
    }
    return '';
}

function play_attr_html(string $id): string
{
    $engines = play_markup_engines();
    if ($engines === []) {
        return '';
    }
    $ids = [];
    $html = '';
    foreach ($engines as $engine) {
        $eid = (string) ($engine['id'] ?? '');
        if ($eid === '' || !preg_match('/^[a-z0-9_-]{1,24}$/', $eid)) {
            continue;
        }
        $ids[] = $eid;
        $html .= ' data-play-label-' . $eid . '="' . h((string) ($engine['label'] ?? $eid)) . '"';
        $url = play_engine_url($eid);
        if ($url !== '') {
            $html .= ' data-play-url-' . $eid . '="' . h($url) . '"';
        }
        $client = (string) ($engine['client'] ?? 'any');
        if ($client !== '' && $client !== 'any') {
            $html .= ' data-play-client-' . $eid . '="' . h($client) . '"';
        }
    }
    if ($ids === []) {
        return '';
    }
    $default = play_default_id();
    if ($default === '') {
        $default = $ids[0];
        foreach ($engines as $engine) {
            if ((string) ($engine['client'] ?? '') === 'ios') {
                $default = (string) $engine['id'];
                break;
            }
        }
    }
    return ' data-play-engines="' . h(implode(' ', $ids)) . '" data-play-default="' . h($default)
        . '" data-play-id="' . h($id) . '"' . $html;
}

function play_detail_buttons(string $id): string
{
    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
        return '';
    }
    $engines = play_markup_engines();
    if ($engines === []) {
        return '';
    }
    $accentId = '';
    foreach ($engines as $engine) {
        if (!empty($engine['available'])) {
            $accentId = (string) $engine['id'];
            break;
        }
    }
    if ($accentId === '') {
        $accentId = (string) ($engines[0]['id'] ?? '');
    }
    $html = '';
    foreach ($engines as $engine) {
        $eid = (string) ($engine['id'] ?? '');
        if ($eid === '' || !preg_match('/^[a-z0-9_-]{1,24}$/', $eid)) {
            continue;
        }
        $class = 'btn detail-kodi-play ' . ($eid === $accentId ? 'btn-accent' : 'btn-ghost');
        $html .= '<button type="button" class="' . $class . '" data-play-engine="' . h($eid) . '"'
            . ' data-play-id="' . h($id) . '" data-play-label-' . $eid . '="' . h((string) ($engine['label'] ?? $eid)) . '"';
        $url = play_engine_url($eid);
        if ($url !== '') {
            $html .= ' data-play-url-' . $eid . '="' . h($url) . '"';
        }
        if ($eid === 'kodi') {
            $html .= ' data-kodi-play data-kodi-id="' . h($id) . '" data-kodi-url="' . h($url) . '"';
        }
        $html .= '>' . h((string) ($engine['label'] ?? $eid)) . '</button>';
    }
    return $html;
}

function play_stream_secret(): string
{
    if (!function_exists('settings_get') || !function_exists('settings_save')) {
        return '';
    }
    $settings = settings_get();
    $secret = function_exists('settings_stream_secret_value')
        ? settings_stream_secret_value($settings['stream_secret'] ?? '')
        : '';
    if ($secret !== '') {
        return $secret;
    }
    try {
        $secret = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        return '';
    }
    $settings['stream_secret'] = $secret;
    if (!settings_save($settings)) {
        return '';
    }
    return $secret;
}

function play_stream_sign(string $id, int $exp): string
{
    $secret = play_stream_secret();
    if ($secret === '' || preg_match('/^[a-f0-9]{16}$/', $id) !== 1 || $exp < 1) {
        return '';
    }
    return hash_hmac('sha256', $id . '|' . (string) $exp, $secret);
}

function play_http_origin(): string
{
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '' || preg_match('/[\s\/\\\\]/', $host) === 1) {
        return '';
    }
    $https = false;
    $httpsRaw = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    if ($httpsRaw !== '' && $httpsRaw !== 'off' && $httpsRaw !== '0') {
        $https = true;
    }
    $scheme = strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? ''));
    if ($scheme === 'https') {
        $https = true;
    } elseif ($scheme === 'http') {
        $https = false;
    }
    $forwarded = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    if ($forwarded === 'https') {
        $https = true;
    } elseif ($forwarded === 'http') {
        $https = false;
    }
    return ($https ? 'https' : 'http') . '://' . $host;
}

function play_public_path(string $path): string
{
    $path = ltrim(str_replace('\\', '/', $path), '/');
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $scriptFile = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $root = rtrim(str_replace('\\', '/', defined('APP_ROOT') ? (string) APP_ROOT : ''), '/');
    $base = '';
    if ($root !== '' && $scriptFile !== '' && str_starts_with($scriptFile, $root . '/')) {
        $rel = substr($scriptFile, strlen($root));
        if ($rel !== '' && $scriptName !== '' && str_ends_with($scriptName, $rel)) {
            $base = substr($scriptName, 0, strlen($scriptName) - strlen($rel));
        }
    }
    return rtrim($base, '/') . '/' . $path;
}

function play_stream_url(string $id, ?int $exp = null): string
{
    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1) {
        return '';
    }
    $exp = $exp ?? (time() + 86400);
    $sig = play_stream_sign($id, $exp);
    $origin = play_http_origin();
    if ($sig === '' || $origin === '') {
        return '';
    }
    return $origin . play_public_path('video/stream.php')
        . '?id=' . rawurlencode($id)
        . '&exp=' . (string) $exp
        . '&sig=' . rawurlencode($sig);
}

function play_vlc_callback(string $httpUrl): string
{
    if ($httpUrl === '' || !preg_match('#^https?://#i', $httpUrl)) {
        return '';
    }
    return 'vlc-x-callback://x-callback-url/stream?url=' . rawurlencode($httpUrl);
}

function play_media_type(string $path): string
{
    $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    $types = [
        'mkv' => 'video/x-matroska',
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'mov' => 'video/quicktime',
        'avi' => 'video/x-msvideo',
        'wmv' => 'video/x-ms-wmv',
        'ts' => 'video/mp2t',
        'm2ts' => 'video/mp2t',
        'mp3' => 'audio/mpeg',
        'flac' => 'audio/flac',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'ogg' => 'audio/ogg',
        'wma' => 'audio/x-ms-wma',
        'wav' => 'audio/wav',
        'aiff' => 'audio/aiff',
    ];
    return $types[$ext] ?? 'application/octet-stream';
}

function play_item_label(array $item): string
{
    $label = trim((string) ($item['display_title'] ?? $item['title'] ?? ''));
    $label = trim((string) (preg_replace('/\s+/', ' ', $label) ?? $label));
    return $label;
}

/**
 * Catalog row for an id, before the file is checked.
 *
 * @return array{catalog: string, item: array<string, mixed>}|null
 */
function play_find_record(string $id): ?array
{
    if (preg_match('/^[a-f0-9]{16}$/', $id) !== 1 || !function_exists('catalog_store_find')) {
        return null;
    }
    $catalog = 'video';
    $item = catalog_store_find('video', $id);
    if (!is_array($item)) {
        $item = catalog_store_find('music', $id);
        if (!is_array($item)) {
            return null;
        }
        $catalog = 'music';
    }
    return ['catalog' => $catalog, 'item' => $item];
}

/**
 * Absolute file for a catalog id, only when it stays inside a configured source.
 *
 * @return array{catalog: string, item: array<string, mixed>, path: string}|null
 */
function play_load_item(string $id): ?array
{
    $record = play_find_record($id);
    if ($record === null) {
        return null;
    }
    $item = $record['item'];
    if (function_exists('library_item_physical') && library_item_physical($item)) {
        return null;
    }
    $relative = str_replace('\\', '/', trim((string) ($item['path'] ?? '')));
    if ($relative === '' || $relative === '.' || $relative === '/' || str_contains($relative, "\0")) {
        return null;
    }
    foreach (explode('/', $relative) as $segment) {
        if ($segment === '..') {
            return null;
        }
    }
    $absolute = function_exists('format_source_path') ? format_source_path($item) : $relative;
    $absolute = function_exists('settings_normalize_path') ? settings_normalize_path($absolute) : $absolute;
    if ($absolute === '' || (function_exists('settings_path_blocked') && settings_path_blocked($absolute))) {
        return null;
    }
    $real = play_file_under_source($absolute);
    if ($real === '') {
        return null;
    }
    return ['catalog' => $record['catalog'], 'item' => $item, 'path' => $real];
}

function play_file_under_source(string $absolute): string
{
    if (!function_exists('kodi_matching_source') || !function_exists('settings_normalize_path')) {
        return '';
    }
    $absolute = settings_normalize_path($absolute);
    $match = kodi_matching_source($absolute);
    $root = settings_normalize_path((string) ($match['root'] ?? ''));
    if ($root === '') {
        return '';
    }
    $realRoot = realpath($root);
    $realFile = realpath($absolute);
    if ($realRoot === false || $realFile === false || !is_file($realFile)) {
        return '';
    }
    $realRoot = settings_normalize_path($realRoot);
    $realFile = settings_normalize_path($realFile);
    if ($realFile !== $realRoot && !str_starts_with($realFile, $realRoot . '/')) {
        return '';
    }
    return $realFile;
}
