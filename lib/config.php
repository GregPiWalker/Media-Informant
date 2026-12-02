<?php
declare(strict_types=1);

/**
 * Media Informant for Synology Web Station. Use the Config screen to set
 * video and music source folders for this NAS, plus the TMDB and xAI API keys.
 * VIDEO_ROOT, MUSIC_ROOT, and TMDB_* below are defaults until Config is
 * saved. Grant the http user read access on those shares and write access
 * on cache/. Browse reads cache only; scan video folders from Config.
 * Keep media files on the shares, not inside this web folder.
 */

define('APP_ROOT', dirname(__DIR__));
define('CACHE_DIR', APP_ROOT . '/cache');
define('VIDEO_ROOT', '/volume1/video');
define('MUSIC_ROOT', '/volume1/music');
define('TMDB_API_KEY', '');
define('TMDB_LANGUAGE', 'en-US');
define('TMDB_IMAGE_BASE', 'https://image.tmdb.org/t/p/w342');
define('TMDB_REQUEST_SLEEP_US', 250000);
/** RiffTrax catalog. Detail comes from /api/dante/product_display/{nid}, not the marketing HTML. */
define('RIFFTRAX_BASE', 'https://www.rifftrax.com');
define('RIFFTRAX_TIMEOUT', 20);
define('RIFFTRAX_USER_AGENT', 'MediaInformant/1.0');
/** Pause between RiffTrax HTTP calls, in microseconds. */
define('RIFFTRAX_REQUEST_SLEEP_US', 200000);
/** How long to keep the site search index (about 1 MB) under cache/rifftrax-index.json. */
define('RIFFTRAX_INDEX_TTL', 604800);
/** xAI Grok key for the unmatched second-pass matcher. Leave empty to disable. Never commit a real key. */
define('XAI_API_KEY', '');
define('XAI_API_URL', 'https://api.x.ai/v1/chat/completions');
define('XAI_MODEL', 'grok-4-1-fast-non-reasoning');
define('XAI_MODEL_FALLBACK', 'grok-4-1-fast');

/**
 * USD per 1M tokens for Scan cost estimates. Not an invoice.
 * Keys are matched against XAI_MODEL / aliases after lowercasing.
 *
 * @return array{input: float, cached: float, output: float}
 */
function grok_token_rate_table(): array
{
    return [
        '4.20' => ['input' => 1.25, 'cached' => 0.20, 'output' => 2.50],
        '4.5' => ['input' => 2.00, 'cached' => 0.50, 'output' => 6.00],
    ];
}

function grok_token_rates(string $model): array
{
    $m = strtolower(str_replace('_', '-', trim($model)));
    $table = grok_token_rate_table();
    $fallback = $table['4.20'];
    if (preg_match('/grok-4[.-]?(5|6)(\b|-|$)/', $m)) {
        return $table['4.5'] + ['fallback' => false];
    }
    if (preg_match('/grok-4[.-]?(20|3)(\b|-|$)/', $m)) {
        return $fallback + ['fallback' => false];
    }
    return $fallback + ['fallback' => true];
}
define('GROK_BATCH_SIZE', 25);
/** Titles sent to Grok in one Smart Search call. Clamp is 10–60. */
define('SMART_SEARCH_BATCH_SIZE', 36);
/** How many Smart Search batches one question may run. Clamp is 1–8. */
define('SMART_SEARCH_MAX_BATCHES', 5);
define('GROK_MIN_CONFIDENCE', 0.75);
define('GROK_BATCH_SLEEP_US', 400000);
define('GROK_BATCHES_PER_REQUEST', 3);
/** Effective only when an xAI key is set. */
define('GROK_RESOLVE_ENABLED', true);
define('GROK_VERIFY_SINGLES', true);
/** Default when cache/grok.pause is missing. The Scan page toggle overrides this live. */
define('GROK_DEV_PAUSE_EACH_BATCH', true);

define('SQLITE_VIDEO_PATH', CACHE_DIR . '/video.sqlite');
define('SQLITE_MUSIC_PATH', CACHE_DIR . '/music.sqlite');
/** If non-empty, migrate-json.php requires this key. Leave empty to disable. */
define('MIGRATE_KEY', '');

require_once __DIR__ . '/view.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/kodi.php';
require_once __DIR__ . '/play.php';
settings_enforce_catalog();
define('VIDEO_EXTENSIONS', ['mkv', 'mp4', 'avi', 'm4v', 'mov', 'wmv', 'ts', 'm2ts']);
define('AUDIO_EXTENSIONS', ['mp3', 'flac', 'm4a', 'aac', 'ogg', 'wma', 'wav', 'aiff']);

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Escape text and keep blank-line breaks visible inside a paragraph.
 */
function h_paragraphs(string $value): string
{
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $chunks = preg_split("/\n{2,}/", trim($value));
    if (!is_array($chunks)) {
        return h($value);
    }
    $bits = [];
    foreach ($chunks as $chunk) {
        $chunk = trim(preg_replace("/[ \t]*\n[ \t]*/", ' ', $chunk) ?? '');
        if ($chunk !== '') {
            $bits[] = h($chunk);
        }
    }
    return implode("<br><br>\n", $bits);
}

/**
 * Allow a RiffTrax detail link only when it points at rifftrax.com.
 */
function rifftrax_page_url(string $url): string
{
    $url = trim($url);
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return '';
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($scheme !== 'https' && $scheme !== 'http') {
        return '';
    }
    if ($host !== 'www.rifftrax.com' && $host !== 'rifftrax.com') {
        return '';
    }
    return $url;
}

function rel_prefix(): string
{
    $root = rtrim(str_replace('\\', '/', APP_ROOT), '/');
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($dir === $root || !str_starts_with($dir, $root . '/')) {
        return '';
    }
    $rel = substr($dir, strlen($root) + 1);
    return str_repeat('../', substr_count($rel, '/') + 1);
}

function app_href(string $path): string
{
    return rel_prefix() . ltrim($path, '/');
}

function lower(string $value): string
{
    return function_exists('mb_strtolower')
        ? mb_strtolower($value, 'UTF-8')
        : strtolower($value);
}

function initial(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '?';
    }
    if (function_exists('mb_substr') && function_exists('mb_strtoupper')) {
        return mb_strtoupper(mb_substr($value, 0, 1, 'UTF-8'), 'UTF-8');
    }
    return strtoupper(substr($value, 0, 1));
}

function theme_pref(): string
{
    $raw = $_COOKIE['media_theme'] ?? 'auto';
    return in_array($raw, ['auto', 'light', 'dark'], true) ? $raw : 'auto';
}

function poster_is_local(?string $posterPath): bool
{
    return is_string($posterPath)
        && preg_match('/^local:[a-f0-9]{16}\.(jpg|png|webp|gif)$/', $posterPath) === 1;
}

function poster_local_disk(?string $posterPath): ?string
{
    if (!poster_is_local($posterPath)) {
        return null;
    }
    $path = CACHE_DIR . '/posters/' . substr((string) $posterPath, 6);
    return is_file($path) ? $path : null;
}

function poster_url(?string $posterPath): ?string
{
    if ($posterPath === null || $posterPath === '') {
        return null;
    }
    if (str_starts_with($posterPath, 'http://') || str_starts_with($posterPath, 'https://')) {
        return $posterPath;
    }
    if (poster_is_local($posterPath)) {
        $disk = poster_local_disk($posterPath);
        if ($disk === null) {
            return null;
        }
        $stamp = filemtime($disk);
        $href = app_href('video/poster.php?file=' . substr($posterPath, 6));
        return $stamp ? $href . '&v=' . $stamp : $href;
    }
    return TMDB_IMAGE_BASE . $posterPath;
}

function format_scanned_at(?int $timestamp): string
{
    if (!$timestamp) {
        return 'Never scanned';
    }
    $diff = time() - $timestamp;
    if ($diff < 60) {
        return 'Just now';
    }
    if ($diff < 3600) {
        $n = intdiv($diff, 60);
        return $n === 1 ? '1 minute ago' : $n . ' minutes ago';
    }
    if ($diff < 86400) {
        $n = intdiv($diff, 3600);
        return $n === 1 ? '1 hour ago' : $n . ' hours ago';
    }
    if ($diff < 172800) {
        return 'Yesterday';
    }
    if ($diff < 2592000) {
        return intdiv($diff, 86400) . ' days ago';
    }
    return date('M j, Y', $timestamp);
}

function format_watched_at(?int $timestamp): string
{
    if (!$timestamp) {
        return '';
    }
    $diff = time() - $timestamp;
    if ($diff < 0) {
        return 'Last watched ' . date('M j, Y', $timestamp);
    }
    if ($diff < 60) {
        return 'Last watched just now';
    }
    if ($diff < 3600) {
        $n = intdiv($diff, 60);
        return $n === 1 ? 'Last watched 1 minute ago' : 'Last watched ' . $n . ' minutes ago';
    }
    if ($diff < 86400) {
        $n = intdiv($diff, 3600);
        return $n === 1 ? 'Last watched 1 hour ago' : 'Last watched ' . $n . ' hours ago';
    }
    if ($diff < 172800) {
        return 'Last watched yesterday';
    }
    if ($diff < 2592000) {
        return 'Last watched ' . intdiv($diff, 86400) . ' days ago';
    }
    return 'Last watched ' . date('M j, Y', $timestamp);
}

function render_start(string $title): void
{
    if (function_exists('db_migrate_on_open')) {
        db_migrate_on_open();
    }
    $pref = theme_pref();
    $resolved = $pref === 'dark' ? 'dark' : 'light';
    $themeColor = $resolved === 'dark' ? '#2c2c31' : '#ffffff';
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html>' . "\n";
    $playPref = function_exists('play_default_preference') ? play_default_preference() : 'auto';
    $iosMark = function_exists('play_client_is_ios') && play_client_is_ios() ? ' data-ios="1"' : '';
    echo '<html lang="en" data-theme="' . h($resolved) . '" data-theme-pref="' . h($pref) . '" data-shell="' . h(app_shell()) . '" data-play-pref="' . h($playPref) . '"' . $iosMark . '>' . "\n";
    ?>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, minimum-scale=1, shrink-to-fit=no, viewport-fit=cover">
<meta name="theme-color" content="<?= h($themeColor) ?>">
<meta name="color-scheme" content="light dark">
<script>
(function () {
  var root = document.documentElement;
  var pref = root.getAttribute('data-theme-pref') || 'auto';
  try {
    var stored = localStorage.getItem('media_theme');
    if (stored === 'auto' || stored === 'light' || stored === 'dark') pref = stored;
  } catch (e) {}
  var resolved = pref;
  if (pref === 'auto') {
    resolved = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  }
  root.setAttribute('data-theme', resolved === 'dark' ? 'dark' : 'light');
  root.setAttribute('data-theme-pref', pref);
  var meta = document.querySelector('meta[name="theme-color"]');
  if (meta) meta.setAttribute('content', resolved === 'dark' ? '#2c2c31' : '#ffffff');

  var shell = 'mobile';
  try {
    if (window.matchMedia('(hover: hover) and (pointer: fine)').matches
        && !window.matchMedia('(pointer: coarse)').matches) {
      shell = 'desktop';
    }
  } catch (e) {}
  root.setAttribute('data-shell', shell);
  try { localStorage.setItem('media_shell', shell); } catch (e) {}
  document.cookie = 'media_shell=' + encodeURIComponent(shell) + ';path=/;max-age=31536000;SameSite=Lax';
  var ua = navigator.userAgent || '';
  var touch = navigator.maxTouchPoints || 0;
  if (/iPhone|iPad|iPod/.test(ua) || (ua.indexOf('Macintosh') !== -1 && touch > 1)) {
    root.setAttribute('data-ios', '1');
  }
})();
</script>
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Media Informant">
<title><?= h($title) ?></title>
<link rel="icon" type="image/png" href="<?= h(app_href('images/' . rawurlencode('informant logo - light theme_160.png'))) ?>">
<link rel="icon" type="image/png" href="<?= h(app_href('images/' . rawurlencode('informant logo - light theme_160.png'))) ?>" media="(prefers-color-scheme: light)">
<link rel="icon" type="image/png" href="<?= h(app_href('images/' . rawurlencode('informant logo - dark theme_160.png'))) ?>" media="(prefers-color-scheme: dark)">
<link rel="stylesheet" href="<?= h(app_href('assets/mobile.css')) ?>?v=101">
</head>
<body>
<?php
}

function render_header(array $opts = []): void
{
    $showSearch = !empty($opts['search']);
    $showBranches = array_key_exists('branches', $opts) ? !empty($opts['branches']) : true;
    if ($showBranches && function_exists('settings_catalog_mode') && settings_catalog_mode() !== 'both') {
        $showBranches = false;
    }
    $section = (string) ($opts['section'] ?? 'home');
    $logoLightSm = app_href('images/' . rawurlencode('informant logo - light theme_160.png'));
    $logoDarkSm = app_href('images/' . rawurlencode('informant logo - dark theme_160.png'));
    $kodiChoices = function_exists('kodi_hosts') ? kodi_hosts() : [];
    $kodiPick = count($kodiChoices) >= 2;
    $kodiSelectedId = '';
    if ($kodiPick && function_exists('kodi_selected_host')) {
        $kodiSelected = kodi_selected_host();
        $kodiSelectedId = is_array($kodiSelected) ? (string) ($kodiSelected['id'] ?? '') : '';
    }
    ?>
<header class="site-header">
  <div class="header-row">
    <div class="brand">
      <button type="button" class="brand-mark" data-about-open aria-label="About Media Informant" aria-haspopup="dialog" aria-controls="about-overlay">
        <img class="brand-logo brand-logo-light" src="<?= h($logoLightSm) ?>" width="160" height="123" alt="">
        <img class="brand-logo brand-logo-dark" src="<?= h($logoDarkSm) ?>" width="160" height="123" alt="">
      </button>
      <a class="brand-text" href="<?= h(app_href('index.php')) ?>">Media Informant</a>
    </div>
    <div class="header-actions">
      <?php
      $discReady = function_exists('settings_xai_key') && trim(settings_xai_key()) !== '' && function_exists('curl_init');
      $onDisc = str_ends_with(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/video/disc.php');
      if ($kodiPick): ?>
      <div class="page-menu header-kodi" data-menu>
        <button type="button" class="btn btn-icon" data-menu-btn aria-expanded="false" aria-controls="kodi-host-menu" aria-haspopup="menu" aria-label="Choose Kodi player">
          <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">
            <path fill="currentColor" fill-rule="evenodd" d="M4 5h16a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Zm5.15 2.35 5.7 3.65-5.7 3.65V7.35ZM8 18.15h8V19.8H8Z"/>
          </svg>
        </button>
        <div class="page-menu-panel" id="kodi-host-menu" data-menu-panel hidden role="menu" aria-label="Kodi player">
          <?php foreach ($kodiChoices as $kodiHost):
              $kodiId = (string) ($kodiHost['id'] ?? '');
              $kodiOn = $kodiId !== '' && $kodiId === $kodiSelectedId;
              ?>
          <button type="button" class="page-menu-item<?= $kodiOn ? ' is-selected' : '' ?>" role="menuitemradio" data-kodi-host="<?= h($kodiId) ?>" aria-checked="<?= $kodiOn ? 'true' : 'false' ?>"><?= h((string) ($kodiHost['name'] ?? 'Kodi')) ?></button>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>
      <button type="button" class="btn btn-icon scan-live-btn" data-scan-live hidden data-scan-status-url="<?= h(app_href('video/scan-status.php')) ?>" data-scan-run-url="<?= h(app_href('video/scan-run.php')) ?>" data-scan-page-url="<?= h(app_href('video/scan.php')) ?>" data-music-scan-page-url="<?= h(app_href('music/scan.php')) ?>" data-grok-run-url="<?= h(app_href('video/resolve-run.php')) ?>" data-grok-page-url="<?= h(app_href('video/scan.php')) ?>" aria-label="Scan in progress" aria-haspopup="dialog" aria-controls="scan-overlay">
        <span class="scan-live-ring" aria-hidden="true"></span>
        <span class="visually-hidden">Scan running</span>
      </button>
      <a class="btn btn-icon<?= $section === 'scan' ? ' is-active' : '' ?>" href="<?= h(app_href('video/scan.php')) ?>" aria-label="Scan"<?= $section === 'scan' ? ' aria-current="page"' : '' ?>>
        <svg viewBox="0 0 24 24" width="28" height="28" aria-hidden="true">
          <path fill="currentColor" d="M7 9H2V7h5v2zm0 3H2v2h5v-2zm13.59 7-3.83-3.83A4.96 4.96 0 0 0 18 12a5 5 0 1 0-5 5c1.02 0 1.96-.3 2.75-.83L19 19.59 20.59 19zM13 15a3 3 0 1 1 0-6 3 3 0 0 1 0 6zM2 19h10v-2H2v2z"/>
        </svg>
      </a>
      <a class="btn btn-icon<?= $section === 'tools' ? ' is-active' : '' ?>" href="<?= h(app_href('tools/index.php')) ?>" aria-label="Tools"<?= $section === 'tools' ? ' aria-current="page"' : '' ?>>
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">
          <path fill="currentColor" d="M22.7 19 13.6 9.9a5.4 5.4 0 0 0-1.5-6.9 5.5 5.5 0 0 0-7.4-1.3L9 6 6 9 1.6 4.7A5.5 5.5 0 0 0 2.9 12a5.4 5.4 0 0 0 6.9 1.5L19 22.7a1.5 1.5 0 0 0 2.1 0l1.6-1.6a1.5 1.5 0 0 0 0-2.1Z"/>
        </svg>
      </a>
      <a class="btn btn-icon<?= $section === 'config' ? ' is-active' : '' ?>" href="<?= h(app_href('config/index.php')) ?>" aria-label="Settings"<?= $section === 'config' ? ' aria-current="page"' : '' ?>>
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">
          <path fill="currentColor" d="M19.14 12.94c.04-.31.06-.63.06-.94s-.02-.63-.06-.94l2.03-1.58a.5.5 0 0 0 .12-.64l-1.92-3.32a.5.5 0 0 0-.6-.22l-2.39.96a7.2 7.2 0 0 0-1.63-.94l-.36-2.54A.5.5 0 0 0 13.9 2h-3.8a.5.5 0 0 0-.49.42l-.36 2.54c-.59.24-1.13.55-1.63.94l-2.39-.96a.5.5 0 0 0-.6.22L2.81 8.48a.5.5 0 0 0 .12.64L4.96 10.7c-.04.31-.06.63-.06.94s.02.63.06.94L2.93 14.16a.5.5 0 0 0-.12.64l1.92 3.32c.13.23.4.32.64.22l2.39-.96c.5.39 1.04.7 1.63.94l.36 2.54c.05.24.25.42.49.42h3.8c.24 0 .44-.18.49-.42l.36-2.54c.59-.24 1.13-.55 1.63-.94l2.39.96c.24.1.51 0 .64-.22l1.92-3.32a.5.5 0 0 0-.12-.64l-2.03-1.58ZM12 15.6A3.6 3.6 0 1 1 12 8.4a3.6 3.6 0 0 1 0 7.2Z"/>
        </svg>
      </a>
      <a class="btn btn-icon<?= $section === 'help' ? ' is-active' : '' ?>" href="<?= h(app_href('help/index.php')) ?>" aria-label="Help"<?= $section === 'help' ? ' aria-current="page"' : '' ?>>
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">
          <circle cx="12" cy="12" r="8.25" fill="none" stroke="currentColor" stroke-width="1.8"/>
          <path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" d="M9.2 9.3a2.8 2.8 0 1 1 3.55 2.65c-.75.28-1.15.85-1.15 1.6V14.2"/>
          <circle cx="11.6" cy="16.85" r="0.95" fill="currentColor"/>
        </svg>
      </a>
      <?php if ($discReady): ?>
      <a class="btn btn-icon<?= $onDisc ? ' is-active' : '' ?>" href="<?= h(app_href('video/disc.php')) ?>" aria-label="Add physical media"<?= $onDisc ? ' aria-current="page"' : '' ?>>
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">
          <path fill="currentColor" d="M9 4.2h6l1.3 2.1H20a1.6 1.6 0 0 1 1.6 1.6v10.2A1.6 1.6 0 0 1 20 19.7H4a1.6 1.6 0 0 1-1.6-1.6V7.9A1.6 1.6 0 0 1 4 6.3h3.7L9 4.2Zm3 12.1a3.7 3.7 0 1 0 0-7.4 3.7 3.7 0 0 0 0 7.4Z"/>
          <circle cx="12" cy="12.6" r="1.35" fill="var(--header-bg)"/>
        </svg>
      </a>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($showBranches): ?>
  <nav class="branch-nav" aria-label="Libraries">
    <a class="branch-tab<?= $section === 'video' ? ' is-active' : '' ?>" href="<?= h(app_href('video/index.php')) ?>"<?= $section === 'video' ? ' aria-current="page"' : '' ?>>
      <svg class="branch-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M8 5v14M16 5v14M3 9h5M3 15h5M16 9h5M16 15h5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M10.5 9.5 15 12l-4.5 2.5v-5z" fill="currentColor"/></svg>
      Video
    </a>
    <a class="branch-tab<?= $section === 'music' ? ' is-active' : '' ?>" href="<?= h(app_href('music/index.php')) ?>"<?= $section === 'music' ? ' aria-current="page"' : '' ?>>
      <svg class="branch-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><circle cx="7" cy="17" r="2.6" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="17" cy="14.5" r="2.6" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M9.6 17V7.2L19.6 5v9.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
      Music
    </a>
  </nav>
  <?php endif; ?>
  <?php if ($showSearch):
      $smartSearch = $section === 'video'
          && function_exists('settings_xai_key')
          && trim(settings_xai_key()) !== ''
          && function_exists('curl_init');
      ?>
  <div class="search-wrap<?= $smartSearch ? ' has-smart' : '' ?>">
    <label class="visually-hidden" for="catalog-search">Search titles</label>
    <input id="catalog-search" type="search" class="search-input" data-search-input placeholder="Find a title" autocomplete="off" autocapitalize="off" enterkeyhint="search" spellcheck="false">
    <?php if ($smartSearch): ?>
    <a class="search-smart" href="<?= h(app_href('video/smart.php')) ?>">Smart</a>
    <?php endif; ?>
    <button type="button" class="search-clear" data-search-clear hidden aria-label="Clear search">
      <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
    </button>
  </div>
  <?php endif; ?>
</header>
<?php
}

function render_end(): void
{
    $scanPage = app_href('video/scan.php');
    $grokPage = app_href('video/resolve.php');
    ?>
<div class="overlay" data-overlay="scan" id="scan-overlay" hidden>
  <div class="overlay-backdrop" data-overlay-dismiss></div>
  <button type="button" class="overlay-close" data-overlay-dismiss aria-label="Close">
    <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
  </button>
  <div class="overlay-pane overlay-pane-scan" role="dialog" aria-modal="true" aria-labelledby="scan-overlay-title">
    <p class="scan-kicker" data-scan-overlay-kicker>Video scan</p>
    <h2 id="scan-overlay-title" data-scan-overlay-title>Video scan progress</h2>
    <p class="overlay-lead" data-scan-overlay-message>No video scan is running.</p>
    <dl class="overlay-stats" data-overlay-stats="tmdb">
      <div><dt>Found</dt><dd data-scan-overlay-found>0</dd></div>
      <div><dt>Unresolved</dt><dd data-scan-overlay-pending>0</dd></div>
      <div><dt>API lookups</dt><dd data-scan-overlay-lookups>0</dd></div>
      <div><dt>Unmatched</dt><dd data-scan-overlay-unmatched>0</dd></div>
      <div><dt>Unidentified</dt><dd data-scan-overlay-unidentified>0</dd></div>
      <div><dt>Files</dt><dd data-scan-overlay-files>—</dd></div>
      <div><dt>Elapsed</dt><dd data-scan-overlay-elapsed>—</dd></div>
      <div data-grok-dependent hidden><dt>Grok matched</dt><dd data-scan-overlay-grok-matched>0</dd></div>
      <div data-grok-dependent hidden><dt>Grok attempted</dt><dd data-scan-overlay-grok-attempted>0</dd></div>
      <div data-grok-dependent hidden><dt>Grok left</dt><dd data-scan-overlay-grok-left>0</dd></div>
      <div data-grok-dependent hidden><dt>Est. Grok cost</dt><dd data-scan-overlay-grok-cost>$0.0000</dd></div>
    </dl>
    <dl class="overlay-stats" data-overlay-stats="grok" hidden>
      <div><dt>Matched</dt><dd data-grok-overlay-matched>0</dd></div>
      <div><dt>Attempted</dt><dd data-grok-overlay-attempted>0</dd></div>
      <div><dt>Left</dt><dd data-grok-overlay-pending>0</dd></div>
      <div><dt>Low confidence</dt><dd data-grok-overlay-low>0</dd></div>
      <div><dt>Rejected ids</dt><dd data-grok-overlay-invalid>0</dd></div>
      <div><dt>Errors</dt><dd data-grok-overlay-errors>0</dd></div>
      <div><dt>Elapsed</dt><dd data-grok-overlay-elapsed>—</dd></div>
    </dl>
    <div class="grok-wait-actions" data-grok-wait-actions hidden>
      <button type="button" class="btn btn-accent btn-block" data-grok-continue>Continue next batch</button>
    </div>
    <a class="btn btn-accent btn-block" data-scan-overlay-link href="<?= h($scanPage) ?>">Open video scan page</a>
  </div>
</div>
<div class="overlay" data-overlay="about" id="about-overlay" hidden>
  <div class="overlay-backdrop" data-overlay-dismiss></div>
  <button type="button" class="overlay-close" data-overlay-dismiss aria-label="Close">
    <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
  </button>
  <div class="overlay-pane overlay-pane-about" role="dialog" aria-modal="true" aria-labelledby="about-overlay-title">
    <div class="about-logo">
      <img class="brand-logo-light" src="<?= h(app_href('images/' . rawurlencode('informant logo - light theme.png'))) ?>" width="1408" height="1084" alt="" loading="lazy">
      <img class="brand-logo-dark" src="<?= h(app_href('images/' . rawurlencode('informant logo - dark theme.png'))) ?>" width="1408" height="1084" alt="" loading="lazy">
    </div>
    <h2 id="about-overlay-title">Media Informant</h2>
    <p class="about-lead">A quiet catalog for the movies, shows, and music on this NAS.</p>
    <p>Browse posters and details without waiting on a folder scan. Refresh Source Folders picks up new and removed files. Scan then matches titles, fetches artwork, and keeps the catalog ready.</p>
    <p class="about-credit">Movie and TV details come from TMDB. Optional Grok help can identify titles TMDB couldn’t. Built for Synology Web Station.</p>
  </div>
</div>
<div class="overlay" data-overlay="poster" id="poster-overlay" hidden>
  <div class="overlay-backdrop" data-overlay-dismiss></div>
  <button type="button" class="overlay-close" data-overlay-dismiss aria-label="Close">
    <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
  </button>
  <div class="overlay-pane overlay-pane-poster" role="dialog" aria-modal="true" aria-labelledby="poster-overlay-title">
    <div class="poster-overlay-frame">
      <img data-poster-overlay-img alt="" hidden>
      <div class="poster-overlay-fallback poster-fallback" data-poster-overlay-fallback hidden aria-hidden="true"><span data-poster-overlay-initial>?</span></div>
    </div>
    <div class="poster-overlay-caption">
      <h2 id="poster-overlay-title" data-poster-overlay-title></h2>
      <p data-poster-overlay-caption></p>
    </div>
  </div>
</div>
<div class="log-console" data-log-console data-log-feed-url="<?= h(app_href('video/log-feed.php')) ?>" data-log-write-url="<?= h(app_href('video/log-write.php')) ?>" data-log-clear-url="<?= h(app_href('video/log-clear.php')) ?>">
  <button type="button" class="log-console-tab" data-log-toggle aria-expanded="false" aria-controls="log-console-panel">Log</button>
  <div class="log-console-panel" id="log-console-panel" hidden>
    <div class="log-console-head">
      <div>
        <h2>Log</h2>
        <p>Kept for 3 days</p>
      </div>
      <div class="log-console-actions">
        <button type="button" class="btn btn-ghost" data-log-verbose aria-pressed="false">Verbose</button>
        <button type="button" class="btn btn-ghost" data-log-download>Download</button>
        <button type="button" class="btn btn-ghost" data-log-clear>Clear</button>
        <button type="button" class="btn btn-ghost" data-log-toggle>Close</button>
      </div>
    </div>
    <ol class="log-console-list" data-log-list></ol>
  </div>
</div>
<script src="<?= h(app_href('assets/app.js')) ?>?v=109" defer></script>
</body>
</html>
<?php
}
