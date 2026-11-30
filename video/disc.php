<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/config.php';
require_once dirname(__DIR__) . '/lib/cache.php';
require_once dirname(__DIR__) . '/lib/settings.php';
require_once dirname(__DIR__) . '/lib/tmdb.php';
require_once dirname(__DIR__) . '/lib/grok.php';

cache_init();

$grokReady = function_exists('grok_has_key') && grok_has_key();
$error = '';
$step = 'upload';
$candidates = [];
$results = [];
$token = '';
$pick = 0;
$chosen = null;

function disc_draft_dir(): string
{
    return CACHE_DIR . '/disc-drafts';
}

function disc_draft_path(string $token): string
{
    return disc_draft_dir() . '/' . $token . '.json';
}

function disc_draft_purge(): void
{
    $dir = disc_draft_dir();
    if (!is_dir($dir)) {
        return;
    }
    $now = time();
    $paths = glob($dir . '/*.json');
    if (!is_array($paths)) {
        return;
    }
    foreach ($paths as $path) {
        if (!is_string($path) || !is_file($path)) {
            continue;
        }
        $mtime = (int) @filemtime($path);
        if ($mtime > 0 && ($now - $mtime) > 7200) {
            @unlink($path);
        }
    }
}

/** @return array<string, mixed>|null */
function disc_draft_load(string $token): ?array
{
    if (preg_match('/^[a-f0-9]{16}$/', $token) !== 1) {
        return null;
    }
    $path = disc_draft_path($token);
    if (!is_file($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        @unlink($path);
        return null;
    }
    $created = (int) ($data['created'] ?? 0);
    if ($created < 1 || (time() - $created) > 7200) {
        @unlink($path);
        return null;
    }
    return $data;
}

/** @param list<array{title:string, year:?int, format:string}> $candidates */
function disc_draft_save(array $candidates): ?string
{
    $dir = disc_draft_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return null;
    }
    try {
        $token = bin2hex(random_bytes(8));
    } catch (Throwable $e) {
        return null;
    }
    $payload = json_encode([
        'created' => time(),
        'candidates' => $candidates,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false || file_put_contents(disc_draft_path($token), $payload, LOCK_EX) === false) {
        return null;
    }
    return $token;
}

/** @param array<string, mixed> $draft
 * @return array{title:string, year:?int, format:string}|null
 */
function disc_candidate(array $draft, int $pick): ?array
{
    $rows = $draft['candidates'] ?? null;
    if (!is_array($rows) || !isset($rows[$pick]) || !is_array($rows[$pick])) {
        return null;
    }
    $title = trim((string) ($rows[$pick]['title'] ?? ''));
    if ($title === '') {
        return null;
    }
    if (strlen($title) > 200) {
        $title = substr($title, 0, 200);
    }
    $year = null;
    if (isset($rows[$pick]['year']) && is_numeric($rows[$pick]['year'])) {
        $n = (int) $rows[$pick]['year'];
        if ($n >= 1870 && $n <= 2100) {
            $year = $n;
        }
    }
    $format = function_exists('library_disc_format')
        ? library_disc_format(['disc_format' => (string) ($rows[$pick]['format'] ?? '')])
        : '';
    return ['title' => $title, 'year' => $year, 'format' => $format];
}

function disc_head(string $tmp): string
{
    $fh = @fopen($tmp, 'rb');
    if ($fh === false) {
        return '';
    }
    $head = fread($fh, 32);
    fclose($fh);
    if (!is_string($head)) {
        return '';
    }
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
        return 'jpeg';
    }
    if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) {
        return 'png';
    }
    // ISO BMFF brands used by iPad photos: heic, heif, avif, and the mif1 still-image brand.
    if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp') {
        $brand = strtolower(substr($head, 8, 4));
        $brand = preg_replace('/[^a-z0-9]/', '', $brand) ?? '';
        return $brand !== '' ? $brand : 'heic';
    }
    $info = @getimagesize($tmp);
    $type = is_array($info) ? (int) ($info[2] ?? 0) : 0;
    if ($type === IMAGETYPE_WEBP) {
        return 'webp';
    }
    if ($type === IMAGETYPE_GIF) {
        return 'gif';
    }
    if (defined('IMAGETYPE_BMP') && $type === IMAGETYPE_BMP) {
        return 'bmp';
    }
    if (defined('IMAGETYPE_AVIF') && $type === IMAGETYPE_AVIF) {
        return 'avif';
    }
    return '';
}

function disc_gd_open(string $tmp): mixed
{
    $info = @getimagesize($tmp);
    $type = is_array($info) ? (int) ($info[2] ?? 0) : 0;
    $img = false;
    if ($type === IMAGETYPE_JPEG && function_exists('imagecreatefromjpeg')) {
        $img = @imagecreatefromjpeg($tmp);
    } elseif ($type === IMAGETYPE_PNG && function_exists('imagecreatefrompng')) {
        $img = @imagecreatefrompng($tmp);
    } elseif ($type === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
        $img = @imagecreatefromwebp($tmp);
    } elseif ($type === IMAGETYPE_GIF && function_exists('imagecreatefromgif')) {
        $img = @imagecreatefromgif($tmp);
    } elseif (defined('IMAGETYPE_BMP') && $type === IMAGETYPE_BMP && function_exists('imagecreatefrombmp')) {
        $img = @imagecreatefrombmp($tmp);
    } elseif (defined('IMAGETYPE_AVIF') && $type === IMAGETYPE_AVIF && function_exists('imagecreatefromavif')) {
        $img = @imagecreatefromavif($tmp);
    }
    if ($img !== false) {
        return $img;
    }
    if (!function_exists('imagecreatefromstring')) {
        return false;
    }
    $raw = @file_get_contents($tmp);
    if (!is_string($raw) || $raw === '') {
        return false;
    }
    return @imagecreatefromstring($raw);
}

/** @param \GdImage|resource $img */
function disc_gd_jpeg_bytes($img): ?string
{
    if (!function_exists('imagejpeg') || !function_exists('imagecreatetruecolor')) {
        return null;
    }
    $width = imagesx($img);
    $height = imagesy($img);
    if ($width < 1 || $height < 1) {
        return null;
    }
    $quality = 85;
    $scale = 1.0;
    for ($attempt = 0; $attempt < 4; $attempt++) {
        $frameWidth = max(1, (int) round($width * $scale));
        $frameHeight = max(1, (int) round($height * $scale));
        $frame = imagecreatetruecolor($frameWidth, $frameHeight);
        if ($frame === false) {
            return null;
        }
        $white = imagecolorallocate($frame, 255, 255, 255);
        imagefilledrectangle($frame, 0, 0, $frameWidth, $frameHeight, $white);
        imagealphablending($frame, true);
        imagecopyresampled($frame, $img, 0, 0, 0, 0, $frameWidth, $frameHeight, $width, $height);
        ob_start();
        $ok = imagejpeg($frame, null, $quality);
        $bytes = ob_get_clean();
        imagedestroy($frame);
        if ($ok && is_string($bytes) && strncmp($bytes, "\xFF\xD8\xFF", 3) === 0 && strlen($bytes) <= 8 * 1024 * 1024) {
            return $bytes;
        }
        $quality = 75;
        $scale *= 0.7;
    }
    return null;
}

function disc_gd_to_jpeg(string $tmp): ?string
{
    $img = disc_gd_open($tmp);
    if ($img === false) {
        return null;
    }
    $bytes = disc_gd_jpeg_bytes($img);
    imagedestroy($img);
    return $bytes;
}

function disc_imagick_to_jpeg(string $tmp): ?string
{
    if (!class_exists('Imagick')) {
        return null;
    }
    try {
        $img = new Imagick();
        $img->readImage($tmp);
        if ($img->getNumberImages() > 1) {
            $img->setIteratorIndex(0);
        }
        $img->setImageBackgroundColor('white');
        if (defined('Imagick::LAYERMETHOD_FLATTEN')) {
            $flat = $img->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            if ($flat instanceof Imagick) {
                $img->clear();
                $img = $flat;
            }
        }
        $img->setImageFormat('jpeg');
        $img->setImageCompressionQuality(85);
        $bytes = $img->getImageBlob();
        if (is_string($bytes) && strlen($bytes) > 8 * 1024 * 1024) {
            $img->thumbnailImage(1600, 1600, true);
            $img->setImageFormat('jpeg');
            $img->setImageCompressionQuality(80);
            $bytes = $img->getImageBlob();
        }
        $img->clear();
        $img->destroy();
        if (!is_string($bytes) || strncmp($bytes, "\xFF\xD8\xFF", 3) !== 0 || strlen($bytes) > 8 * 1024 * 1024) {
            return null;
        }
        return $bytes;
    } catch (Throwable $e) {
        return null;
    }
}

function disc_tool(string $name): ?string
{
    $name = basename($name);
    if ($name === '' || $name === '.' || $name === '..') {
        return null;
    }
    $roots = [
        '/usr/local/bin/',
        '/usr/bin/',
        '/bin/',
        '/opt/bin/',
        '/usr/syno/bin/',
        '/var/packages/ImageMagick/target/bin/',
        '/var/packages/ffmpeg/target/bin/',
    ];
    foreach ($roots as $root) {
        $path = $root . $name;
        if (@is_executable($path)) {
            return $path;
        }
    }
    return null;
}

/** @param list<string> $args */
function disc_run(array $args): bool
{
    if ($args === [] || !function_exists('proc_open')) {
        return false;
    }
    $cmd = '';
    foreach ($args as $arg) {
        $cmd .= ($cmd === '' ? '' : ' ') . escapeshellarg($arg);
    }
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return false;
    }
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($proc) === 0;
}

function disc_stage_dir(): string
{
    return CACHE_DIR . '/disc-incoming';
}

function disc_stage_purge(): void
{
    $dir = disc_stage_dir();
    if (!is_dir($dir)) {
        return;
    }
    $now = time();
    $paths = glob($dir . '/*');
    if (!is_array($paths)) {
        return;
    }
    foreach ($paths as $path) {
        if (!is_string($path) || !is_file($path)) {
            continue;
        }
        $mtime = (int) @filemtime($path);
        if ($mtime > 0 && ($now - $mtime) > 3600) {
            @unlink($path);
        }
    }
}

function disc_stage_path(string $suffix): ?string
{
    $dir = disc_stage_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return null;
    }
    try {
        $name = bin2hex(random_bytes(8));
    } catch (Throwable $e) {
        return null;
    }
    return $dir . '/' . $name . $suffix;
}

function disc_stage_upload(string $tmp): ?string
{
    disc_stage_purge();
    $dest = disc_stage_path('.bin');
    if ($dest === null || !@move_uploaded_file($tmp, $dest) || !is_file($dest)) {
        if (is_string($dest) && $dest !== '') {
            @unlink($dest);
        }
        return null;
    }
    return $dest;
}

function disc_cli_to_jpeg(string $tmp): ?string
{
    $dest = disc_stage_path('.jpg');
    if ($dest === null) {
        return null;
    }
    $attempts = [];
    foreach (['heif-convert', 'magick', 'convert'] as $name) {
        $bin = disc_tool($name);
        if ($bin !== null) {
            $attempts[] = [$bin, $tmp, $dest];
        }
    }
    $ffmpeg = disc_tool('ffmpeg');
    if ($ffmpeg !== null) {
        $attempts[] = [$ffmpeg, '-y', '-i', $tmp, $dest];
    }
    foreach ($attempts as $args) {
        @unlink($dest);
        disc_run($args);
        if (!is_file($dest)) {
            continue;
        }
        $bytes = @file_get_contents($dest);
        @unlink($dest);
        if (is_string($bytes) && strncmp($bytes, "\xFF\xD8\xFF", 3) === 0 && strlen($bytes) <= 8 * 1024 * 1024) {
            return $bytes;
        }
    }
    @unlink($dest);
    return null;
}

function disc_convert_to_jpeg(string $tmp): ?string
{
    $bytes = disc_gd_to_jpeg($tmp);
    if ($bytes === null) {
        $bytes = disc_imagick_to_jpeg($tmp);
    }
    if ($bytes === null) {
        $bytes = disc_cli_to_jpeg($tmp);
    }
    return $bytes;
}

/** @return array{ok:bool, error:string, url:string, converted?:bool, from?:string} */
function disc_cover_data_url(): array
{
    $fail = static function (string $error): array {
        return ['ok' => false, 'error' => $error, 'url' => ''];
    };
    if (!isset($_FILES['cover']) || !is_array($_FILES['cover'])) {
        return $fail('Choose a photo of the case.');
    }
    $file = $_FILES['cover'];
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        return $fail('Choose a photo of the case.');
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return $fail('That photo is too large. Use a picture under 8 MB.');
    }
    if ($err !== UPLOAD_ERR_OK) {
        return $fail('That photo could not be uploaded.');
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return $fail('That photo could not be uploaded.');
    }
    if ($size < 1 || $size > 8 * 1024 * 1024) {
        return $fail('That photo is too large. Use a picture under 8 MB.');
    }
    // Synology keeps the upload in /volume1/@tmp, outside open_basedir. Move it into cache/ before reading.
    $staged = disc_stage_upload($tmp);
    if ($staged === null) {
        return $fail('That photo could not be read. Check that cache/ is writable.');
    }
    try {
        $kind = disc_head($staged);
        $info = @getimagesize($staged);
        $type = is_array($info) ? (int) ($info[2] ?? 0) : 0;
        $bytes = null;
        $mime = '';
        $converted = false;
        if ($kind === 'jpeg' && $type === IMAGETYPE_JPEG) {
            $mime = 'image/jpeg';
            $bytes = @file_get_contents($staged);
        } elseif ($kind === 'png' && $type === IMAGETYPE_PNG) {
            $mime = 'image/png';
            $bytes = @file_get_contents($staged);
        } else {
            $bytes = disc_convert_to_jpeg($staged);
            if ($bytes === null) {
                return $fail('That photo could not be converted to JPEG. Grok accepts a JPEG or PNG.');
            }
            $mime = 'image/jpeg';
            $converted = true;
        }
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 8 * 1024 * 1024) {
            return $fail('That photo could not be read.');
        }
        return [
            'ok' => true,
            'error' => '',
            'url' => 'data:' . $mime . ';base64,' . base64_encode($bytes),
            'converted' => $converted,
            'from' => $kind,
        ];
    } finally {
        @unlink($staged);
    }
}

/** @return list<array<string, mixed>> */
function disc_lookup_results(string $title, ?int $year): array
{
    if (!function_exists('tmdb_has_key') || !tmdb_has_key() || !function_exists('tmdb_search_results')) {
        return [];
    }
    $movie = tmdb_search_results($title, $year, 1, 'movie');
    $tv = tmdb_search_results($title, $year, 1, 'tv');
    $out = [];
    $seen = [];
    $rows = array_merge(
        is_array($movie['results'] ?? null) ? $movie['results'] : [],
        is_array($tv['results'] ?? null) ? $tv['results'] : []
    );
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['tmdb_id'] ?? 0);
        $media = (string) ($row['media_type'] ?? 'movie') === 'tv' ? 'tv' : 'movie';
        if ($id < 1) {
            continue;
        }
        $key = $media . ':' . $id;
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $row['media_type'] = $media;
        $out[] = $row;
        if (count($out) >= 8) {
            break;
        }
    }
    return $out;
}

function disc_new_id(): string
{
    for ($i = 0; $i < 5; $i++) {
        try {
            $id = bin2hex(random_bytes(8));
        } catch (Throwable $e) {
            break;
        }
        $existing = function_exists('catalog_store_find') ? catalog_store_find('video', $id) : null;
        if (!is_array($existing)) {
            return $id;
        }
    }
    return substr(hash('sha256', (string) microtime(true)), 0, 16);
}

/** @return array<string, mixed> */
function disc_shell(string $id, string $title, ?int $year, string $format): array
{
    $item = [
        'id' => $id,
        'root' => library_physical_root(),
        'path' => 'disc/' . $id,
        'filename' => '',
        'title' => $title,
        'display_title' => $title,
        'year' => $year,
        'kind' => 'movie',
        'grouped' => false,
        'status' => 'unidentified',
        'match_source' => 'none',
        'material' => 'physical',
        'genres' => [],
        'overview' => '',
        'category' => '',
    ];
    if ($year !== null) {
        $item['year_source'] = 'user';
    }
    if ($format !== '') {
        $item['disc_format'] = $format;
    }
    return $item;
}

/**
 * @return array{ok:bool, error:string}
 */
function disc_stamp_physical(string $id, string $format): array
{
    $updated = cache_update_item($id, static function (array $row) use ($id, $format): array {
        $row['material'] = 'physical';
        $row['root'] = library_physical_root();
        $row['path'] = 'disc/' . $id;
        $row['filename'] = '';
        $row['grouped'] = false;
        if ($format !== '') {
            $row['disc_format'] = $format;
        } else {
            unset($row['disc_format']);
        }
        return $row;
    });
    if ($updated === null) {
        return ['ok' => false, 'error' => 'Could not save the disc. Check that cache/ is writable.'];
    }
    return ['ok' => true, 'error' => ''];
}

/**
 * @return array{ok:bool, error:string}
 */
function disc_commit_tmdb(string $id, int $tmdbId, string $mediaType, string $format): array
{
    $failed = ['ok' => false, 'error' => 'Could not load that title from TMDB. Try another result.'];
    if ($tmdbId < 1 || !function_exists('tmdb_fetch_details') || !function_exists('cache_apply_tmdb_match')) {
        return $failed;
    }
    if ($mediaType !== 'tv') {
        $mediaType = 'movie';
    }
    $meta = function_exists('cache_read_title_for')
        ? cache_read_title_for($tmdbId, $mediaType)
        : (function_exists('cache_read_title') ? cache_read_title($tmdbId) : null);
    $missingOverview = !is_array($meta) || trim((string) ($meta['overview'] ?? '')) === '';
    $missingRating = function_exists('tmdb_has_rating') && !tmdb_has_rating($meta);
    $missingRuntime = function_exists('tmdb_has_runtime') && !tmdb_has_runtime($meta);
    if ($missingOverview || $missingRating || $missingRuntime || !is_array($meta)) {
        $fetched = tmdb_fetch_details($tmdbId, $mediaType);
        if (is_array($fetched) && (string) ($fetched['media_type'] ?? '') === $mediaType) {
            if ($missingOverview || !is_array($meta)) {
                $meta = is_array($meta) ? array_merge($meta, $fetched) : $fetched;
            } else {
                if ($missingRating && function_exists('tmdb_copy_rating')) {
                    $meta = tmdb_copy_rating($meta, $fetched);
                }
                if ($missingRuntime && function_exists('tmdb_has_runtime') && tmdb_has_runtime($fetched) && function_exists('tmdb_minutes_value')) {
                    $meta['runtime'] = tmdb_minutes_value($fetched['runtime'] ?? null);
                }
            }
            if (function_exists('cache_write_title_for')) {
                cache_write_title_for($tmdbId, $meta, $mediaType);
            } elseif (function_exists('cache_write_title')) {
                cache_write_title($tmdbId, $meta);
            }
        }
    }
    if (!is_array($meta) || empty($meta['tmdb_id'])) {
        return $failed;
    }
    $updated = cache_update_item($id, static function (array $row) use ($meta, $format, $id): array {
        $row = cache_apply_tmdb_match($row, $meta, 'manual');
        $row['material'] = 'physical';
        $row['root'] = library_physical_root();
        $row['path'] = 'disc/' . $id;
        $row['filename'] = '';
        $row['grouped'] = false;
        if ($format !== '') {
            $row['disc_format'] = $format;
        } else {
            unset($row['disc_format']);
        }
        return $row;
    });
    if ($updated === null) {
        return ['ok' => false, 'error' => 'Could not save the disc. Check that cache/ is writable.'];
    }
    return ['ok' => true, 'error' => ''];
}

/** @param callable():array{ok:bool, error:string, id?:string} $work
 * @return array{ok:bool, error:string, id?:string}
 */
function disc_with_lock(callable $work): array
{
    $lock = function_exists('scan_lock_open') ? scan_lock_open() : false;
    if (function_exists('scan_lock_try') && !scan_lock_try($lock)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        return ['ok' => false, 'error' => 'A scan is running. Wait until it finishes.'];
    }
    try {
        return $work();
    } finally {
        if (function_exists('scan_lock_release')) {
            scan_lock_release($lock);
        } elseif (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

if ($grokReady && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $getToken = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';
    $draft = disc_draft_load($getToken);
    if (is_array($draft)) {
        $token = $getToken;
        $candidates = [];
        foreach (is_array($draft['candidates'] ?? null) ? $draft['candidates'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $one = disc_candidate(['candidates' => [$row]], 0);
            if ($one !== null) {
                $candidates[] = $one;
            }
        }
        if ($candidates !== []) {
            $step = 'candidates';
        }
    }
}

if ($grokReady && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $error = 'That photo is too large. Use a picture under 8 MB.';
}

if ($grokReady && $error === '' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'analyze') {
        disc_draft_purge();
        $photo = disc_cover_data_url();
        if (!$photo['ok']) {
            $error = $photo['error'];
        } else {
            if (!empty($photo['converted']) && function_exists('app_log')) {
                $from = strtolower((string) ($photo['from'] ?? ''));
                if (preg_match('/^[a-z0-9]{2,8}$/', $from) !== 1) {
                    $from = 'other';
                }
                app_log('grok', 'Disc cover converted to JPEG.', ['from' => $from]);
            }
            $read = grok_identify_disc($photo['url']);
            $photo = ['ok' => false, 'error' => '', 'url' => ''];
            if (!$read['ok']) {
                $error = (string) ($read['error'] ?? 'Grok could not read that photo.');
                if (function_exists('app_log')) {
                    app_log('grok', 'Disc cover could not be read. ' . $error, [], 'warn');
                }
            } elseif ($read['candidates'] === []) {
                $error = 'No disc title was found in that photo. Try the front or the back of the case.';
                if (function_exists('app_log')) {
                    app_log('grok', 'Disc cover did not match a video case.');
                }
            } else {
                $savedToken = disc_draft_save($read['candidates']);
                if ($savedToken === null) {
                    $error = 'Could not keep those titles. Check that cache/ is writable.';
                } else {
                    $token = $savedToken;
                    $candidates = $read['candidates'];
                    $step = 'candidates';
                    if (function_exists('app_log')) {
                        app_log('grok', 'Disc cover produced ' . count($candidates) . ' title candidate' . (count($candidates) === 1 ? '' : 's') . '.');
                    }
                }
            }
        }
    } elseif ($action === 'lookup' || $action === 'save') {
        $token = isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '';
        $pick = isset($_POST['pick']) && is_numeric($_POST['pick']) ? (int) $_POST['pick'] : -1;
        $draft = disc_draft_load($token);
        $chosen = is_array($draft) ? disc_candidate($draft, $pick) : null;
        if ($chosen === null) {
            $error = 'That title choice expired. Take the photo again.';
            $token = '';
        } elseif ($action === 'lookup') {
            if (!function_exists('tmdb_has_key') || !tmdb_has_key()) {
                $error = 'TMDB is not configured. You can still add the disc without a match.';
            }
            $results = disc_lookup_results($chosen['title'], $chosen['year']);
            $candidates = is_array($draft['candidates'] ?? null) ? $draft['candidates'] : [$chosen];
            $step = 'results';
        } else {
            $tmdbId = isset($_POST['tmdb_id']) && is_numeric($_POST['tmdb_id']) ? (int) $_POST['tmdb_id'] : 0;
            $mediaType = (string) ($_POST['media_type'] ?? 'movie') === 'tv' ? 'tv' : 'movie';
            $matchRow = null;
            if ($tmdbId > 0) {
                foreach (disc_lookup_results($chosen['title'], $chosen['year']) as $row) {
                    if ((int) ($row['tmdb_id'] ?? 0) === $tmdbId && (string) ($row['media_type'] ?? 'movie') === $mediaType) {
                        $matchRow = $row;
                        break;
                    }
                }
                if ($matchRow === null) {
                    $error = 'That TMDB title is not one of the results for this disc.';
                    $results = disc_lookup_results($chosen['title'], $chosen['year']);
                    $step = 'results';
                }
            }
            if ($error === '') {
                $format = $chosen['format'];
                $title = $chosen['title'];
                $year = $chosen['year'];
                $saved = disc_with_lock(static function () use ($title, $year, $format, $tmdbId, $mediaType): array {
                    if (!function_exists('catalog_store_update_one')) {
                        return ['ok' => false, 'error' => 'Could not save the disc. Check that cache/ is writable.'];
                    }
                    $id = disc_new_id();
                    $shell = disc_shell($id, $title, $year, $format);
                    if (!catalog_store_update_one('video', $shell)) {
                        return ['ok' => false, 'error' => 'Could not save the disc. Check that cache/ is writable.'];
                    }
                    if ($tmdbId > 0) {
                        $committed = disc_commit_tmdb($id, $tmdbId, $mediaType, $format);
                        if (!$committed['ok']) {
                            disc_stamp_physical($id, $format);
                            return ['ok' => true, 'error' => '', 'id' => $id, 'matched' => false];
                        }
                        return ['ok' => true, 'error' => '', 'id' => $id, 'matched' => true];
                    }
                    return ['ok' => true, 'error' => '', 'id' => $id, 'matched' => false];
                });
                if (empty($saved['ok'])) {
                    $error = (string) ($saved['error'] ?? 'Could not save the disc.');
                    $results = $tmdbId > 0 ? disc_lookup_results($title, $year) : [];
                    $step = 'results';
                } else {
                    $id = (string) ($saved['id'] ?? '');
                    @unlink(disc_draft_path($token));
                    if (function_exists('app_log')) {
                        app_log('title', 'Added physical disc “' . $title . '”.', [
                            'id' => $id,
                            'matched' => !empty($saved['matched']) ? 'yes' : 'no',
                            'format' => $format !== '' ? 'yes' : 'no',
                        ]);
                    }
                    header('Location: title.php?id=' . rawurlencode($id), true, 303);
                    exit;
                }
            }
        }
    }
}

require app_view('disc');
