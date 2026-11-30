<?php
declare(strict_types=1);

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/parser.php';
require_once __DIR__ . '/folders.php';
require_once __DIR__ . '/sources.php';

final class SkipJunkFilter extends RecursiveFilterIterator
{
    /** @var list<string> */
    private array $excludes;

    public function __construct(RecursiveIterator $iterator, array $excludes = [])
    {
        parent::__construct($iterator);
        $this->excludes = $excludes;
    }

    public function accept(): bool
    {
        $current = $this->current();
        $name = $current instanceof SplFileInfo ? $current->getFilename() : (string) $current;
        $l = strtolower($name);
        if ($l === '@eadir' || $l === '#recycle' || $l === '@recycle' || $l === '#snapshot') {
            return false;
        }
        if ($this->excludes !== [] && $current instanceof SplFileInfo) {
            $full = str_replace('\\', '/', $current->getPathname());
            if (settings_path_is_excluded($full, $this->excludes)) {
                return false;
            }
        }
        return true;
    }

    public function hasChildren(): bool
    {
        return $this->accept() && parent::hasChildren();
    }

    public function getChildren(): ?RecursiveFilterIterator
    {
        $inner = $this->getInnerIterator();
        if (!$inner instanceof RecursiveIterator || !$inner->hasChildren()) {
            return null;
        }
        $children = $inner->getChildren();
        if (!$children instanceof RecursiveIterator) {
            return null;
        }
        return new self($children, $this->excludes);
    }
}

function scanner_relative(string $root, string $fullPath): string
{
    $root = settings_normalize_path($root);
    $full = str_replace('\\', '/', $fullPath);
    if (str_starts_with($full, $root . '/')) {
        return substr($full, strlen($root) + 1);
    }
    return ltrim($full, '/');
}

function scanner_is_video(string $filename): bool
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return in_array($ext, VIDEO_EXTENSIONS, true);
}

function scan_files(string $root, ?array $excludes = null, ?callable $progress = null, ?array $extensions = null): array
{
    $files = [];
    if (!is_dir($root) || !is_readable($root)) {
        return $files;
    }
    $useVideo = $extensions === null;
    if ($useVideo) {
        $extensions = defined('VIDEO_EXTENSIONS') ? VIDEO_EXTENSIONS : ['mkv', 'mp4', 'avi', 'm4v', 'mov', 'wmv', 'ts', 'm2ts'];
        $excludes ??= settings_video_excludes();
    } else {
        $excludes ??= [];
    }
    $allowedExt = [];
    foreach ($extensions as $ext) {
        $ext = strtolower(ltrim((string) $ext, '.'));
        if ($ext !== '') {
            $allowedExt[$ext] = true;
        }
    }

    try {
        $inner = new RecursiveDirectoryIterator(
            $root,
            FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO
        );
        $filtered = new SkipJunkFilter($inner, $excludes);
        $iterator = new RecursiveIteratorIterator(
            $filtered,
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        $iterator->setMaxDepth(24);
    } catch (UnexpectedValueException $e) {
        return $files;
    }

    foreach ($iterator as $fileinfo) {
        if (scan_cancelled()) {
            break;
        }
        if (!$fileinfo instanceof SplFileInfo || !$fileinfo->isFile()) {
            continue;
        }
        $name = $fileinfo->getFilename();
        if ($name === '' || $name[0] === '.') {
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || !isset($allowedExt[$ext])) {
            continue;
        }

        try {
            $normalizedRoot = settings_normalize_path($root);
            $files[] = [
                'root' => $normalizedRoot,
                'path' => scanner_relative($root, $fileinfo->getPathname()),
                'filename' => $name,
                'mtime' => (int) $fileinfo->getMTime(),
                'size' => (int) $fileinfo->getSize(),
            ];
            if ($progress && count($files) % 15 === 0) {
                $progress(count($files));
            }
        } catch (RuntimeException $e) {
            continue;
        }
    }

    return $files;
}

function scan_cancel_path(): string
{
    return CACHE_DIR . '/scan.cancel';
}

function scan_request_cancel(): void
{
    cache_init();
    $path = scan_cancel_path();
    clearstatcache(true, $path);
    @file_put_contents($path, (string) time());
    clearstatcache(true, $path);
    $status = scan_status_read();
    if (($status['state'] ?? '') === 'running') {
        scan_status_write([
            'cancel_requested' => true,
            'phase' => 'stopping',
            'message' => 'Stop requested. Finishing the current ' . scan_catalog_label((string) ($status['catalog'] ?? 'video')) . ' step…',
        ]);
        if (function_exists('app_log')) {
            app_log('scan', 'Stop requested for the ' . scan_catalog_title((string) ($status['catalog'] ?? 'video')) . ' scan.', [], 'warn');
        }
    }
}

function scan_clear_cancel(): void
{
    $path = scan_cancel_path();
    clearstatcache(true, $path);
    if (is_file($path)) {
        @unlink($path);
        clearstatcache(true, $path);
    }
}

function scan_cancelled(): bool
{
    $path = scan_cancel_path();
    clearstatcache(true, $path);
    return is_file($path);
}

function scan_match_key(string $title, ?int $year): string
{
    return lower($title) . '|' . ($year ?? '');
}

function scan_item_key(array $row): string
{
    return (string) ($row['root'] ?? '') . "\n" . (string) ($row['path'] ?? '');
}

/**
 * Library rows for this job. Files gone from a walked source are omitted.
 * Items on a configured root we could not read are kept. Roots no longer
 * in Config are omitted.
 *
 * @return list<array<string, mixed>>
 */
function scan_job_catalog_items(array $job): array
{
    $files = is_array($job['files'] ?? null) ? $job['files'] : [];
    $live = [];
    foreach ($files as $file) {
        if (!is_array($file) || (string) ($file['path'] ?? '') === '') {
            continue;
        }
        $live[scan_item_key($file)] = true;
    }

    $walked = [];
    foreach (is_array($job['walked_roots'] ?? null) ? $job['walked_roots'] : [] as $root) {
        $root = (string) $root;
        if ($root !== '') {
            $walked[$root] = true;
        }
    }
    if ($walked === [] && empty($job['lookup_only'])) {
        foreach ($files as $file) {
            if (!is_array($file)) {
                continue;
            }
            $root = (string) ($file['root'] ?? '');
            if ($root !== '') {
                $walked[$root] = true;
            }
        }
    }

    $configured = [];
    foreach (is_array($job['roots'] ?? null) ? $job['roots'] : [] as $root) {
        $root = function_exists('settings_normalize_path')
            ? settings_normalize_path((string) $root)
            : (string) $root;
        if ($root !== '') {
            $configured[$root] = true;
        }
    }

    $processed = [];
    foreach (is_array($job['items'] ?? null) ? $job['items'] : [] as $item) {
        if (!is_array($item) || (string) ($item['path'] ?? '') === '') {
            continue;
        }
        $processed[scan_item_key($item)] = $item;
    }

    $out = [];
    $seen = [];
    foreach ($processed as $key => $item) {
        $out[] = $item;
        $seen[$key] = true;
    }

    $old = cache_read_library();
    foreach (is_array($old['items'] ?? null) ? $old['items'] : [] as $item) {
        if (!is_array($item)) {
            continue;
        }
        if (function_exists('library_item_physical') && library_item_physical($item)) {
            $key = scan_item_key($item);
            if ($key === '' || $key === "\n") {
                $key = 'physical:' . (string) ($item['id'] ?? '');
            }
            if (isset($seen[$key])) {
                continue;
            }
            $out[] = $item;
            $seen[$key] = true;
            continue;
        }
        if ((string) ($item['path'] ?? '') === '') {
            continue;
        }
        $key = scan_item_key($item);
        if (isset($seen[$key])) {
            continue;
        }
        $root = (string) ($item['root'] ?? '');
        if ($root !== '' && isset($walked[$root])) {
            if (!isset($live[$key])) {
                continue;
            }
            $out[] = $item;
            $seen[$key] = true;
            continue;
        }
        if ($root !== '' && isset($configured[$root])) {
            $out[] = $item;
            $seen[$key] = true;
        }
    }
    return $out;
}

function scan_job_strip_excluded(): void
{
    $job = scan_job_read();
    if (($job['state'] ?? '') !== 'running') {
        return;
    }
    $excludes = settings_video_excludes();
    if ($excludes === []) {
        return;
    }
    $changed = false;
    $droppedIds = [];
    if (isset($job['files']) && is_array($job['files'])) {
        $files = [];
        foreach ($job['files'] as $file) {
            if (!is_array($file)) {
                continue;
            }
            if (settings_path_is_excluded(format_source_path($file), $excludes)) {
                $changed = true;
                continue;
            }
            $files[] = $file;
        }
        $job['files'] = $files;
    }
    if (isset($job['items']) && is_array($job['items'])) {
        $items = [];
        foreach ($job['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (settings_item_excluded($item, $excludes, [])) {
                $id = (string) ($item['id'] ?? '');
                if ($id !== '') {
                    $droppedIds[$id] = true;
                }
                $changed = true;
                continue;
            }
            $items[] = $item;
        }
        $job['items'] = $items;
    }
    if (isset($job['grok_queue']) && is_array($job['grok_queue'])) {
        $queue = [];
        $removedBeforeIndex = 0;
        $gIndex = (int) ($job['grok_index'] ?? 0);
        foreach ($job['grok_queue'] as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if ($id !== '' && isset($droppedIds[$id])) {
                if ($i < $gIndex) {
                    $removedBeforeIndex++;
                }
                $changed = true;
                continue;
            }
            $queue[] = $row;
        }
        $job['grok_queue'] = $queue;
        $job['grok_index'] = max(0, $gIndex - $removedBeforeIndex);
        $job['grok_index'] = min((int) $job['grok_index'], count($queue));
    }
    if ($changed) {
        scan_job_write($job);
    }
}

function scan_count_dropped_items(array $before, array $after): int
{
    $keep = [];
    foreach ($after as $item) {
        if (is_array($item)) {
            $keep[scan_item_key($item)] = true;
        }
    }
    $n = 0;
    foreach ($before as $item) {
        if (!is_array($item) || (string) ($item['path'] ?? '') === '') {
            continue;
        }
        if (!isset($keep[scan_item_key($item)])) {
            $n++;
        }
    }
    return $n;
}

function library_is_manual(array $item): bool
{
    return library_match_source($item) === 'manual';
}

function library_touch(array $item, array $file): array
{
    $item['root'] = (string) ($file['root'] ?? $item['root'] ?? '');
    $item['path'] = (string) ($file['path'] ?? $item['path'] ?? '');
    $item['filename'] = (string) ($file['filename'] ?? $item['filename'] ?? '');
    $item['mtime'] = (int) $file['mtime'];
    $item['size'] = (int) $file['size'];
    $item['category'] = settings_category_for_root($item['root']);
    return $item;
}

function scan_file_from_item(array $item): array
{
    return [
        'root' => (string) ($item['root'] ?? ''),
        'path' => (string) ($item['path'] ?? ''),
        'filename' => (string) ($item['filename'] ?? basename((string) ($item['path'] ?? ''))),
        'mtime' => (int) ($item['mtime'] ?? 0),
        'size' => (int) ($item['size'] ?? 0),
    ];
}

function scan_discovered_item(array $file, ?array $prev): array
{
    if ($prev !== null) {
        return library_carry_file($prev, $file);
    }
    $root = (string) ($file['root'] ?? '');
    $path = (string) ($file['path'] ?? '');
    $category = settings_category_for_root($root);
    $parsed = scan_parse_path($root, $path, $category);
    $title = $parsed['title'] !== '' ? $parsed['title'] : strip_extension((string) ($file['filename'] ?? ''));
    $year = $parsed['year'];
    return [
        'id' => cache_item_id($path, $root),
        'root' => $root,
        'path' => $path,
        'filename' => $file['filename'] ?? '',
        'mtime' => (int) ($file['mtime'] ?? 0),
        'size' => (int) ($file['size'] ?? 0),
        'title' => $title,
        'year' => $year,
        'season' => $parsed['season'],
        'episode' => $parsed['episode'],
        'kind' => (string) ($parsed['kind'] ?? 'movie'),
        'grouped' => library_item_kind(['kind' => (string) ($parsed['kind'] ?? 'movie')]) === 'show' || !empty($parsed['grouped']),
        'episode_title' => (string) ($parsed['episode_title'] ?? ''),
        'part' => (string) ($parsed['part'] ?? ''),
        'category' => $category,
        'tmdb_id' => null,
        'status' => 'unidentified',
        'poster_path' => null,
        'display_title' => $title,
        'match_source' => 'none',
        'genres' => [],
    ];
}

/**
 * Keep a music file that is still on disk. A new file is an unidentified track.
 *
 * @param array<string, mixed> $file
 * @param array<string, mixed>|null $prev
 * @return array<string, mixed>
 */
function scan_discovered_music_item(array $file, ?array $prev): array
{
    $root = (string) ($file['root'] ?? '');
    $path = (string) ($file['path'] ?? '');
    $filename = (string) ($file['filename'] ?? basename(str_replace('\\', '/', $path)));
    $category = function_exists('settings_category_for_root') ? settings_category_for_root($root) : '';
    if ($prev !== null) {
        $item = $prev;
        $item['root'] = $root;
        $item['path'] = $path;
        $item['filename'] = $filename;
        $item['mtime'] = (int) ($file['mtime'] ?? 0);
        $item['size'] = (int) ($file['size'] ?? 0);
        $item['category'] = $category;
        $item['kind'] = 'track';
        $item['grouped'] = false;
        return $item;
    }
    $title = function_exists('strip_extension') ? strip_extension($filename) : $filename;
    return [
        'id' => cache_item_id($path, $root),
        'root' => $root,
        'path' => $path,
        'filename' => $filename,
        'mtime' => (int) ($file['mtime'] ?? 0),
        'size' => (int) ($file['size'] ?? 0),
        'title' => $title,
        'year' => null,
        'season' => null,
        'episode' => null,
        'kind' => 'track',
        'grouped' => false,
        'episode_title' => '',
        'part' => '',
        'category' => $category,
        'tmdb_id' => null,
        'status' => 'unidentified',
        'poster_path' => null,
        'display_title' => $title,
        'match_source' => 'none',
        'genres' => [],
    ];
}

/**
 * Walk present roots and merge files into one catalog with no title lookups.
 * A root that is not mounted is omitted. Files already stored for that root stay.
 *
 * @param list<string> $roots
 * @return array{ok: bool, added: int, kept: int, dropped: int, files: int, skipped: int, roots: list<string>, error?: string}
 */
function catalog_discover_roots(array $roots, string $catalog = 'video'): array
{
    $catalog = function_exists('db_normalize_catalog') ? db_normalize_catalog($catalog) : ($catalog === 'music' ? 'music' : 'video');
    $isMusic = $catalog === 'music';
    $stats = [
        'ok' => true,
        'added' => 0,
        'kept' => 0,
        'dropped' => 0,
        'files' => 0,
        'skipped' => 0,
        'roots' => [],
    ];
    $requested = [];
    $walk = [];
    foreach ($roots as $root) {
        $root = settings_normalize_path((string) $root);
        if ($root === '' || isset($requested[$root])) {
            continue;
        }
        $requested[$root] = true;
        if (!is_dir($root) || !is_readable($root)) {
            continue;
        }
        if (function_exists('source_is_present') && !source_is_present($root)) {
            continue;
        }
        $walk[] = $root;
    }
    $stats['skipped'] = count($requested) - count($walk);
    if ($walk === []) {
        if ($requested !== [] && function_exists('app_log')) {
            $label = $isMusic ? 'music' : 'video';
            app_log('scan', 'Refresh skipped ' . $stats['skipped'] . ' absent ' . $label . ' source' . ($stats['skipped'] === 1 ? '' : 's') . '. Catalog unchanged.', [
                'catalog' => $catalog,
                'skipped' => $stats['skipped'],
            ]);
        }
        return $stats;
    }

    if ($isMusic) {
        $oldItems = function_exists('catalog_store_load') ? catalog_store_load('music') : [];
        $old = ['items' => $oldItems, 'scanned_at' => null];
    } else {
        $old = cache_read_library();
        $oldItems = is_array($old['items'] ?? null) ? $old['items'] : [];
    }
    $oldItems = is_array($oldItems) ? $oldItems : [];
    [$oldByPath] = scan_index_library($old);
    $absSeen = [];
    foreach ($oldItems as $item) {
        if (!is_array($item)) {
            continue;
        }
        $abs = function_exists('format_source_path') ? format_source_path($item) : '';
        $abs = settings_normalize_path($abs);
        if ($abs !== '') {
            $absSeen[$abs] = $item;
        }
    }

    $audioExt = defined('AUDIO_EXTENSIONS') ? AUDIO_EXTENSIONS : ['mp3', 'flac', 'm4a', 'aac', 'ogg', 'wma', 'wav', 'aiff'];
    $musicExcludes = function_exists('settings_music_excludes') ? settings_music_excludes() : [];
    $foundFiles = [];
    $foundItems = [];
    foreach ($walk as $root) {
        $batch = $isMusic ? scan_files($root, $musicExcludes, null, $audioExt) : scan_files($root);
        $stats['files'] += count($batch);
        foreach ($batch as $file) {
            if (!is_array($file)) {
                continue;
            }
            $foundFiles[] = $file;
            $abs = settings_normalize_path(
                rtrim((string) ($file['root'] ?? ''), '/') . '/' . ltrim((string) ($file['path'] ?? ''), '/')
            );
            $prev = $oldByPath[(string) ($file['root'] ?? '') . "\n" . (string) ($file['path'] ?? '')]
                ?? $oldByPath[(string) ($file['path'] ?? '')]
                ?? null;
            if ($prev === null && $abs !== '' && isset($absSeen[$abs])) {
                $other = $absSeen[$abs];
                $otherRoot = settings_normalize_path((string) ($other['root'] ?? ''));
                if ($otherRoot !== $root) {
                    continue;
                }
                $prev = $other;
            }
            $item = $isMusic ? scan_discovered_music_item($file, is_array($prev) ? $prev : null) : scan_discovered_item($file, $prev);
            $foundItems[] = $item;
            if ($prev) {
                $stats['kept']++;
            } else {
                $stats['added']++;
            }
        }
    }

    $walkedSet = array_fill_keys($walk, true);
    $out = [];
    $seen = [];
    foreach ($foundItems as $item) {
        $key = scan_item_key($item);
        $out[] = $item;
        $seen[$key] = true;
    }
    foreach ($oldItems as $item) {
        if (!is_array($item)) {
            continue;
        }
        if (function_exists('library_item_physical') && library_item_physical($item)) {
            $key = scan_item_key($item);
            if (!isset($seen[$key])) {
                $out[] = $item;
                $seen[$key] = true;
            }
            continue;
        }
        if ((string) ($item['path'] ?? '') === '') {
            continue;
        }
        $key = scan_item_key($item);
        if (isset($seen[$key])) {
            continue;
        }
        $itemRoot = settings_normalize_path((string) ($item['root'] ?? ''));
        if (isset($walkedSet[$itemRoot])) {
            $stats['dropped']++;
            continue;
        }
        $out[] = $item;
        $seen[$key] = true;
    }

    if (!$isMusic && function_exists('folder_learn_from_files')) {
        folder_learn_from_files($foundFiles, $walk);
    }
    if ($isMusic) {
        $wrote = function_exists('catalog_store_save') && catalog_store_save('music', $out, time());
        if (!$wrote) {
            $stats['ok'] = false;
            $stats['error'] = 'Could not write the music catalog database.';
            return $stats;
        }
    } else {
        $library = [
            'version' => 1,
            'scanned_at' => $old['scanned_at'] ?? null,
            'video_roots' => settings_video_roots(),
            'items' => $out,
        ];
        if (!cache_write_library($library)) {
            $stats['ok'] = false;
            $stats['error'] = 'Could not write the video catalog database.';
            return $stats;
        }
    }
    $stats['roots'] = $walk;
    if (function_exists('app_log')) {
        $label = $isMusic ? 'music' : 'video';
        app_log('scan', 'Refreshed ' . count($walk) . ' ' . $label . ' source' . (count($walk) === 1 ? '' : 's')
            . '. Added ' . $stats['added'] . ', kept ' . $stats['kept'] . ', dropped ' . $stats['dropped']
            . ', skipped ' . $stats['skipped'] . ' absent.', $stats);
    }
    return $stats;
}

function library_carry_file(array $item, array $file): array
{
    $item = library_touch($item, $file);
    $parsed = scan_parse_path((string) ($item['root'] ?? ''), $item['path'], (string) ($item['category'] ?? ''));
    $item['season'] = $parsed['season'];
    $item['episode'] = $parsed['episode'];
    if (!library_has_custom_episode_title($item)) {
        $item['episode_title'] = (string) ($parsed['episode_title'] ?? '');
    }
    $item['part'] = (string) ($parsed['part'] ?? '');
    if (!library_has_user_kind($item)) {
        $item['kind'] = (string) ($parsed['kind'] ?? $item['kind'] ?? 'movie');
        if ($parsed['title'] !== '') {
            $item['title'] = $parsed['title'];
            if (($item['status'] ?? '') !== 'matched') {
                $item = library_set_auto_title($item, $parsed['title']);
            }
        }
    }
    if (library_item_kind($item) === 'show') {
        $item['grouped'] = true;
    } elseif (!library_has_user_grouped($item)) {
        $item['grouped'] = !empty($parsed['grouped']);
    }
    return $item;
}

function scan_status_path(): string
{
    return CACHE_DIR . '/scan-status.json';
}

function scan_status_defaults(): array
{
    return [
        'state' => 'idle',
        'phase' => '',
        'total' => 0,
        'pending' => 0,
        'processed' => 0,
        'lookups' => 0,
        'matched' => 0,
        'found' => 0,
        'unmatched' => 0,
        'unidentified' => 0,
        'mode' => 'retry',
        'message' => '',
        'started_at' => null,
        'updated_at' => null,
        'cancel_requested' => false,
        'paused' => false,
        'grok_queued' => 0,
        'grok_attempted' => 0,
        'grok_matched' => 0,
        'grok_cleared' => 0,
        'grok_skipped' => 0,
        'grok_left' => 0,
        'grok_batches' => 0,
        'grok_prompt_tokens' => 0,
        'grok_completion_tokens' => 0,
        'grok_cached_tokens' => 0,
        'grok_cost_usd' => 0.0,
        'grok_cost_label' => '$0.0000',
        'grok_enabled' => false,
        'grok_pause' => true,
        'kind' => 'scan',
        'catalog' => 'video',
        'lookup_targets' => scan_options_defaults(),
    ];
}

function scan_catalog_normalize(string $catalog): string
{
    return $catalog === 'music' ? 'music' : 'video';
}

function scan_catalog_label(string $catalog): string
{
    return scan_catalog_normalize($catalog) === 'music' ? 'music' : 'video';
}

function scan_catalog_title(string $catalog): string
{
    return scan_catalog_normalize($catalog) === 'music' ? 'Music' : 'Video';
}

function scan_job_catalog(array $job): string
{
    return scan_catalog_normalize((string) ($job['catalog'] ?? 'video'));
}

function scan_lock_path(): string
{
    return CACHE_DIR . '/scan.lock';
}

/** @return resource|false */
function scan_lock_open()
{
    return @fopen(scan_lock_path(), 'c');
}

/** @param resource|false $lock */
function scan_lock_try($lock): bool
{
    return is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB);
}

/** @param resource|false $lock */
function scan_lock_release($lock): void
{
    if (!is_resource($lock)) {
        return;
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

function scan_busy_status(): array
{
    $scan = scan_status_read();
    if (($scan['state'] ?? '') === 'running') {
        return array_merge($scan, [
            'ok' => true,
            'busy' => true,
            'kind' => 'scan',
        ]);
    }
    if (function_exists('grok_status_read')) {
        $grok = grok_status_read();
        if (($grok['state'] ?? '') === 'running') {
            return array_merge($grok, [
                'ok' => true,
                'busy' => true,
                'kind' => 'grok',
            ]);
        }
    }
    return array_merge($scan, [
        'ok' => true,
        'busy' => true,
        'kind' => 'scan',
    ]);
}

function scan_options_defaults(): array
{
    return [
        'unidentified' => true,
        'unmatched' => true,
        'matched_grok' => false,
        'matched_direct' => false,
    ];
}

function scan_options_path(string $catalog = 'video'): string
{
    return CACHE_DIR . '/scan-options-' . scan_catalog_normalize($catalog) . '.json';
}

function scan_option_bool(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (int) $value === 1;
    }
    $s = strtolower(trim((string) $value));
    return $s === '1' || $s === 'true' || $s === 'yes' || $s === 'on';
}

function scan_options_read(string $catalog = 'video'): array
{
    $defaults = scan_options_defaults();
    $data = function_exists('cache_read_json') ? cache_read_json(scan_options_path($catalog)) : null;
    if (!is_array($data)) {
        return $defaults;
    }
    foreach ($defaults as $key => $fallback) {
        if (array_key_exists($key, $data)) {
            $defaults[$key] = scan_option_bool($data[$key]);
        }
    }
    return $defaults;
}

function scan_options_write(string $catalog, array $options): array
{
    $next = scan_options_write_normalize($options);
    if (function_exists('cache_write_atomic')) {
        cache_write_atomic(scan_options_path($catalog), $next);
    }
    return $next;
}

function scan_options_summary(array $targets): string
{
    $labels = [
        'unidentified' => 'unidentified',
        'unmatched' => 'unmatched',
        'matched_grok' => 'matched (Grok)',
        'matched_direct' => 'matched (Direct)',
    ];
    $on = [];
    foreach ($labels as $key => $label) {
        if (!empty($targets[$key])) {
            $on[] = $label;
        }
    }
    return $on === [] ? 'no file states' : implode(', ', $on);
}

function scan_lookup_targets_from(array $job): array
{
    $targets = $job['lookup_targets'] ?? null;
    if (is_array($targets)) {
        return scan_options_write_normalize($targets);
    }
    $mode = scan_normalize_mode((string) ($job['mode'] ?? 'retry'));
    $defaults = scan_options_defaults();
    if ($mode === 'unidentified') {
        $defaults['unmatched'] = false;
    }
    return $defaults;
}

function scan_options_write_normalize(array $options): array
{
    $next = scan_options_defaults();
    foreach ($next as $key => $_) {
        if (array_key_exists($key, $options)) {
            $next[$key] = scan_option_bool($options[$key]);
        }
    }
    return $next;
}

function scan_grok_cost_fields(array $job): array
{
    $usd = (float) ($job['grok_cost_usd'] ?? 0);
    $label = function_exists('grok_format_usd') ? grok_format_usd($usd) : ('$' . number_format($usd, 4, '.', ''));
    return [
        'grok_batches' => (int) ($job['grok_batches'] ?? 0),
        'grok_prompt_tokens' => (int) ($job['grok_prompt_tokens'] ?? 0),
        'grok_completion_tokens' => (int) ($job['grok_completion_tokens'] ?? 0),
        'grok_cached_tokens' => (int) ($job['grok_cached_tokens'] ?? 0),
        'grok_cost_usd' => $usd,
        'grok_cost_label' => $label,
    ];
}

function scan_status_read(): array
{
    $data = cache_read_json(scan_status_path());
    if (!is_array($data)) {
        $data = scan_status_defaults();
    } else {
        $data = array_merge(scan_status_defaults(), $data);
    }
    if (function_exists('grok_live_enabled')) {
        $data['grok_enabled'] = grok_live_enabled();
    }
    $pause = function_exists('grok_dev_pause_each_batch') ? grok_dev_pause_each_batch() : true;
    $data['grok_pause'] = $pause;
    if (!$pause || !empty($data['cancel_requested'])) {
        $data['paused'] = false;
    } elseif (($data['state'] ?? '') === 'running' && empty($data['paused'])) {
        $job = function_exists('scan_job_read') ? scan_job_read() : [];
        if (($job['state'] ?? '') === 'running' && !empty($job['wait_continue'])) {
            $data['paused'] = true;
        }
    }
    $data['kind'] = 'scan';
    $data['catalog'] = scan_catalog_normalize((string) ($data['catalog'] ?? 'video'));
    $data['lookup_targets'] = scan_lookup_targets_from(['lookup_targets' => $data['lookup_targets'] ?? null, 'mode' => $data['mode'] ?? 'retry']);
    return $data;
}

function scan_normalize_mode(string $mode): string
{
    return $mode === 'unidentified' ? 'unidentified' : 'retry';
}

function scan_file_needs_lookup(?array $prev, bool $unchanged, array $targets): bool
{
    if ($prev === null) {
        return !empty($targets['unidentified']);
    }
    return scan_lookup_skip_reason($prev, $targets) === '';
}

/**
 * Why a catalog file is left out of this scan, or an empty string when it is included.
 */
function scan_lookup_skip_reason(array $item, array $targets): string
{
    if (library_is_manual($item)) {
        return 'manual';
    }
    $status = library_item_status($item);
    if ($status === 'unidentified') {
        return !empty($targets['unidentified']) ? '' : 'unidentified';
    }
    if ($status === 'unmatched') {
        return !empty($targets['unmatched']) ? '' : 'unmatched';
    }
    if ($status === 'matched') {
        $source = library_match_source($item);
        if ($source === 'grok') {
            return !empty($targets['matched_grok']) ? '' : 'matched_grok';
        }
        if ($source === 'direct') {
            return !empty($targets['matched_direct']) ? '' : 'matched_direct';
        }
        if ($source === 'rifftrax') {
            return 'matched_rifftrax';
        }
        if ($source === 'mst3k') {
            return 'matched_mst3k';
        }
        return 'manual';
    }
    return !empty($targets['unidentified']) ? '' : 'unidentified';
}

/**
 * @param array<string, int> $skipped
 */
function scan_skip_tally(array &$skipped, string $reason): void
{
    if ($reason === '') {
        return;
    }
    $skipped[$reason] = (int) ($skipped[$reason] ?? 0) + 1;
}

/**
 * @param array<string, int> $skipped
 */
function scan_empty_lookup_message(string $scopeLabel, string $noun, array $targets, array $skipped): string
{
    $options = scan_options_summary($targets);
    $where = $scopeLabel !== ''
        ? ('No files in ' . $scopeLabel)
        : ('No ' . $noun . ' files');
    $msg = $where . ' match the current scan options (' . $options . ').';
    $counts = [];
    $labels = [
        'unmatched' => 'unmatched',
        'unidentified' => 'unidentified',
        'matched_grok' => 'matched by Grok',
        'matched_direct' => 'matched directly',
        'matched_rifftrax' => 'matched from RiffTrax',
        'matched_mst3k' => 'matched from MST3K',
        'manual' => 'matched by you',
        'absent' => 'on an absent source',
        'missing' => 'missing from disk',
    ];
    foreach ($labels as $key => $label) {
        $n = (int) ($skipped[$key] ?? 0);
        if ($n > 0) {
            $counts[] = $n . ' ' . $label;
        }
    }
    if ($counts !== []) {
        $msg .= ' Skipped ' . implode(', ', $counts) . '.';
    }
    $hints = [];
    if (!empty($skipped['unidentified'])) {
        $hints[] = 'Turn on Unidentified in Scan options to include files that have not been scanned yet.';
    }
    if (!empty($skipped['unmatched'])) {
        $hints[] = 'Turn on Unmatched in Scan options to include files that were already scanned without a confident match.';
    }
    if (!empty($skipped['matched_grok'])) {
        $hints[] = 'Turn on Matched (Grok) in Scan options to look those up again.';
    }
    if (!empty($skipped['matched_direct'])) {
        $hints[] = 'Turn on Matched (Direct) in Scan options to look those up again.';
    }
    if (!empty($skipped['matched_rifftrax']) || !empty($skipped['matched_mst3k']) || !empty($skipped['manual'])) {
        $hints[] = 'Clear Matches to look up titles that are already matched. Scan options do not include those.';
    }
    if (!empty($skipped['absent'])) {
        $hints[] = 'Mount the source drive, or remove that source in Config.';
    }
    if (!empty($skipped['missing'])) {
        $hints[] = 'Those files are no longer at the stored path.';
    }
    if ($hints !== []) {
        $msg .= ' ' . implode(' ', $hints);
    }
    return $msg . ' Catalog unchanged.';
}

function scan_tally_status(array &$job, string $status): void
{
    if ($status === 'unidentified') {
        $job['unidentified'] = (int) ($job['unidentified'] ?? 0) + 1;
        return;
    }
    if ($status !== 'matched') {
        $job['unmatched'] = (int) ($job['unmatched'] ?? 0) + 1;
    }
}

function scan_grok_match_phrase(array $job): string
{
    $matched = (int) ($job['grok_matched'] ?? 0);
    $attempted = (int) ($job['grok_attempted'] ?? 0);
    if ($attempted > 0 && $matched > $attempted) {
        $choice = $attempted === 1 ? 'choice' : 'choices';
        return 'Grok matched ' . $matched . ' from ' . $attempted . ' Grok ' . $choice;
    }
    return 'Grok matched ' . $matched . ' of ' . $attempted;
}

function scan_lookup_message(int $found, int $pending, string $catalog = 'video'): string
{
    $noun = scan_catalog_label($catalog);
    if ($pending <= 0) {
        return 'Refreshing ' . $noun . ' catalog…';
    }
    return 'Looking up ' . $noun . ' titles: found ' . $found . ' of ' . $pending . '.';
}

function scan_status_write(array $patch): void
{
    $current = scan_status_read();
    if (!array_key_exists('catalog_unchanged', $patch)) {
        $patch['catalog_unchanged'] = false;
    }
    $next = array_merge($current, $patch, ['updated_at' => time()]);
    cache_write_atomic(scan_status_path(), $next);
}

function scan_job_path(): string
{
    return CACHE_DIR . '/scan-job.json';
}

function scan_job_read(): array
{
    $data = cache_read_json(scan_job_path());
    return is_array($data) ? $data : ['state' => 'idle'];
}

function scan_job_write(array $job): void
{
    if (!cache_write_atomic(scan_job_path(), $job)) {
        throw new RuntimeException('Could not write scan job. Check cache/ permissions.');
    }
}

function scan_job_clear(): void
{
    $path = scan_job_path();
    clearstatcache(true, $path);
    if (is_file($path)) {
        @unlink($path);
        clearstatcache(true, $path);
    }
}

function scan_index_library(array $library): array
{
    $oldByPath = [];
    $known = [];
    foreach ($library['items'] as $item) {
        if (!is_array($item)) {
            continue;
        }
        if (!empty($item['path'])) {
            $rootKey = (string) ($item['root'] ?? '');
            $oldByPath[$rootKey . "\n" . $item['path']] = $item;
            if ($rootKey === '') {
                $oldByPath[$item['path']] = $item;
            }
        }
        $lookupKnown = (string) ($item['lookup_source'] ?? '');
        $siteKnown = ($item['status'] ?? '') === 'matched'
            && ($lookupKnown === 'RiffTrax' || $lookupKnown === 'MST3K')
            && (string) ($item['lookup_id'] ?? '') !== '';
        if ((($item['status'] ?? '') === 'matched' && !empty($item['tmdb_id']) || $siteKnown) && !empty($item['title'])) {
            $known[scan_match_key((string) $item['title'], $item['year'] ?? null)] = $item;
            if (!empty($item['display_title'])) {
                $known[scan_match_key((string) $item['display_title'], $item['year'] ?? null)] = $item;
            }
        }
    }
    return [$oldByPath, $known];
}

function scan_job_write_library(array $job): void
{
    $items = scan_job_catalog_items($job);
    $library = [
        'version' => 1,
        'scanned_at' => time(),
        'video_roots' => $job['roots'] ?? settings_video_roots(),
        'items' => $items,
    ];
    if (!cache_write_library($library)) {
        throw new RuntimeException('Could not write the video catalog database. Check cache/ permissions.');
    }
    if (function_exists('cache_prune_orphan_titles')) {
        cache_prune_orphan_titles($items);
    }
}

function scan_tv_show_folder(string $path, array $item): string
{
    if (!function_exists('search_query_tv_folders')) {
        return '';
    }
    $kind = (string) ($item['kind'] ?? '');
    $tv = $kind === 'show' || (function_exists('search_query_path_is_tv') && search_query_path_is_tv($path, tmdb_search_meta_from_item($item)));
    if (!$tv) {
        return '';
    }
    return (string) (search_query_tv_folders($path)['show'] ?? '');
}

function scan_tv_season_folder(string $path): string
{
    if (!function_exists('search_query_tv_folders')) {
        return '';
    }
    return (string) (search_query_tv_folders($path)['season'] ?? '');
}

function scan_tv_store_show(array &$job, string $folder, array $meta): void
{
    if ($folder === '' || empty($meta['tmdb_id'])) {
        return;
    }
    if (!isset($job['tv_shows']) || !is_array($job['tv_shows'])) {
        $job['tv_shows'] = [];
    }
    $job['tv_shows'][$folder] = [
        'tmdb_id' => (int) $meta['tmdb_id'],
        'title' => (string) ($meta['title'] ?? ''),
        'year' => $meta['year'] ?? null,
        'poster_path' => $meta['poster_path'] ?? null,
        'genres' => cache_string_list($meta['genres'] ?? []),
        'pending' => false,
    ];
}

function scan_part_bundle_key(array $item): string
{
    $part = trim((string) ($item['part'] ?? ''));
    if (!preg_match('/^Part (\d{1,2})$/', $part) || (int) substr($part, 5) < 1) {
        $named = function_exists('parse_named_part') ? parse_named_part((string) ($item['filename'] ?? '')) : null;
        if ($named === null) {
            return '';
        }
        $part = $named['part'];
    }
    $kind = function_exists('library_item_kind') ? library_item_kind($item) : (string) ($item['kind'] ?? 'movie');
    if ($kind === 'show') {
        $show = scan_tv_show_folder((string) ($item['path'] ?? ''), $item);
        if ($show === '') {
            $show = lower((string) ($item['title'] ?? ''));
        }
        $epTitle = lower(trim((string) ($item['episode_title'] ?? '')));
        return 'show|' . lower($show) . '|' . (string) ($item['season'] ?? '') . '|' . (string) ($item['episode'] ?? '') . '|' . $epTitle;
    }
    return 'title|' . $kind . '|' . lower((string) ($item['title'] ?? '')) . '|' . (string) ($item['year'] ?? '');
}

function scan_part_bundle_from_item(array $item): array
{
    $bundle = [
        'tmdb_id' => (int) ($item['tmdb_id'] ?? 0),
        'title' => (string) ($item['display_title'] ?? $item['title'] ?? ''),
        'year' => $item['year'] ?? null,
        'poster_path' => $item['poster_path'] ?? null,
        'genres' => $item['genres'] ?? [],
        'overview' => (string) ($item['overview'] ?? ''),
        'episode_title' => (string) ($item['episode_title'] ?? ''),
        'season' => $item['season'] ?? null,
        'episode' => $item['episode'] ?? null,
        'match_source' => (string) ($item['match_source'] ?? 'direct'),
        'status' => (string) ($item['status'] ?? 'matched'),
        'pending' => false,
        'miss' => false,
        'candidates' => is_array($item['tmdb_candidates'] ?? null) ? $item['tmdb_candidates'] : [],
        'lookup_source' => (string) ($item['lookup_source'] ?? ''),
        'lookup_id' => (string) ($item['lookup_id'] ?? ''),
        'detail_url' => (string) ($item['detail_url'] ?? ''),
        'original_year' => isset($item['original_year']) && is_numeric($item['original_year']) ? (int) $item['original_year'] : null,
        'lookup_candidates' => is_array($item['lookup_candidates'] ?? null) ? $item['lookup_candidates'] : [],
    ];
    if (isset($item['vote_average']) && is_numeric($item['vote_average'])) {
        $bundle['vote_average'] = (float) $item['vote_average'];
        if (isset($item['vote_count']) && is_numeric($item['vote_count'])) {
            $bundle['vote_count'] = max(0, (int) $item['vote_count']);
        }
    }
    if (isset($item['runtime']) && is_numeric($item['runtime']) && (int) $item['runtime'] > 0) {
        $bundle['runtime'] = (int) $item['runtime'];
    }
    return $bundle;
}

function scan_part_apply_bundle(array $item, array $bundle): array
{
    if (!empty($bundle['miss'])) {
        $item['status'] = 'unmatched';
        $item['match_source'] = 'none';
        $item['tmdb_candidates'] = is_array($bundle['candidates'] ?? null) ? $bundle['candidates'] : [];
        return $item;
    }
    $bundleLookup = (string) ($bundle['lookup_source'] ?? '');
    $siteBundle = ($bundleLookup === 'RiffTrax' || $bundleLookup === 'MST3K')
        && (string) ($bundle['lookup_id'] ?? '') !== '';
    if (!empty($bundle['pending']) || ((int) ($bundle['tmdb_id'] ?? 0) < 1 && !$siteBundle)) {
        $item['status'] = 'unidentified';
        $item['match_source'] = 'none';
        $item['tmdb_candidates'] = is_array($bundle['candidates'] ?? null) ? $bundle['candidates'] : [];
        if (is_array($bundle['lookup_candidates'] ?? null) && $bundle['lookup_candidates'] !== []) {
            $item['lookup_candidates'] = $bundle['lookup_candidates'];
            $item['lookup_source'] = $bundleLookup === 'MST3K' ? 'MST3K' : 'RiffTrax';
        }
        $item['part_bundle'] = scan_part_bundle_key($item);
        return $item;
    }
    if ($siteBundle) {
        $item['tmdb_id'] = null;
        $item['lookup_source'] = $bundleLookup === 'MST3K' ? 'MST3K' : 'RiffTrax';
        $item['lookup_id'] = (string) $bundle['lookup_id'];
        $item['detail_url'] = (string) ($bundle['detail_url'] ?? '');
        if (isset($bundle['original_year']) && is_numeric($bundle['original_year'])) {
            $item['original_year'] = (int) $bundle['original_year'];
        }
    }
    $item['tmdb_id'] = $siteBundle ? null : (int) $bundle['tmdb_id'];
    $item['status'] = 'matched';
    $item['poster_path'] = $bundle['poster_path'] ?? null;
    $item['genres'] = function_exists('cache_string_list') ? cache_string_list($bundle['genres'] ?? []) : ($bundle['genres'] ?? []);
    if (function_exists('library_reset_primary_genre')) {
        $item = library_reset_primary_genre($item);
    } elseif (function_exists('library_forget_primary_genre')) {
        $item = library_forget_primary_genre($item);
    }
    $item['overview'] = (string) ($bundle['overview'] ?? '');
    if (isset($bundle['vote_count']) && function_exists('tmdb_copy_rating')) {
        $item = tmdb_copy_rating($item, $bundle);
    } elseif (isset($bundle['vote_average']) && is_numeric($bundle['vote_average'])) {
        $item['vote_average'] = (float) $bundle['vote_average'];
        unset($item['vote_count']);
    }
    if (function_exists('tmdb_copy_runtime')) {
        $item = tmdb_copy_runtime($item, $bundle);
    }
    if (!empty($bundle['episode_title'])
        && (!function_exists('library_has_custom_episode_title') || !library_has_custom_episode_title($item))) {
        $item['episode_title'] = (string) $bundle['episode_title'];
    }
    if (isset($bundle['season']) && $bundle['season'] !== null && $bundle['season'] !== '') {
        $item['season'] = (int) $bundle['season'];
    }
    if (isset($bundle['episode']) && $bundle['episode'] !== null && $bundle['episode'] !== '') {
        $item['episode'] = (int) $bundle['episode'];
    }
    $source = (string) ($bundle['match_source'] ?? 'direct');
    $item['match_source'] = $source === 'tmdb' ? 'direct' : $source;
    $display = (string) ($bundle['title'] ?? '');
    if ($display !== '' && (!function_exists('library_has_custom_title') || !library_has_custom_title($item))) {
        $item = library_set_auto_title($item, $display);
    }
    if (!empty($bundle['year'])) {
        $item['year'] = (int) $bundle['year'];
    }
    return $item;
}

function scan_part_remember(array &$job, array $item, bool $pending = false, bool $miss = false, string $key = ''): void
{
    if ($key === '') {
        $key = scan_part_bundle_key($item);
    }
    if ($key === '') {
        return;
    }
    if (!isset($job['part_bundles']) || !is_array($job['part_bundles'])) {
        $job['part_bundles'] = [];
    }
    if ($miss) {
        $job['part_bundles'][$key] = [
            'tmdb_id' => 0,
            'pending' => false,
            'miss' => true,
            'candidates' => is_array($item['tmdb_candidates'] ?? null) ? $item['tmdb_candidates'] : [],
        ];
        return;
    }
    if ($pending || (($item['status'] ?? '') !== 'matched')) {
        $job['part_bundles'][$key] = [
            'tmdb_id' => 0,
            'pending' => true,
            'miss' => false,
            'candidates' => is_array($item['tmdb_candidates'] ?? null) ? $item['tmdb_candidates'] : [],
            'lookup_source' => (string) ($item['lookup_source'] ?? ''),
            'lookup_candidates' => is_array($item['lookup_candidates'] ?? null) ? $item['lookup_candidates'] : [],
        ];
        $item['part_bundle'] = $key;
        return;
    }
    $job['part_bundles'][$key] = scan_part_bundle_from_item($item);
}

function scan_part_backfill(array &$job, string $key, array $source): void
{
    if ($key === '') {
        return;
    }
    $bundle = scan_part_bundle_from_item($source);
    if (!isset($job['part_bundles']) || !is_array($job['part_bundles'])) {
        $job['part_bundles'] = [];
    }
    $job['part_bundles'][$key] = $bundle;
    foreach ($job['items'] as $i => $row) {
        if (!is_array($row) || scan_part_bundle_key($row) !== $key) {
            continue;
        }
        if (($row['status'] ?? '') === 'matched' && (!empty($row['tmdb_id']) || (string) ($row['lookup_id'] ?? '') !== '')) {
            continue;
        }
        $job['items'][$i] = scan_part_apply_bundle($row, $bundle);
        if (($job['items'][$i]['status'] ?? '') === 'matched') {
            $job['found'] = (int) ($job['found'] ?? 0) + 1;
        }
    }
}

function scan_cached_title(array $item, array $source, int $tmdbId): ?array
{
    if ($tmdbId < 1) {
        return null;
    }
    $mediaType = function_exists('cache_title_media_for_match')
        ? cache_title_media_for_match($item, $source)
        : (((string) ($item['kind'] ?? '') === 'show' || (string) ($source['kind'] ?? '') === 'show') ? 'tv' : 'movie');
    if (function_exists('tmdb_load_typed_title')) {
        return tmdb_load_typed_title($tmdbId, $mediaType, false);
    }
    if (function_exists('cache_read_title_for')) {
        return cache_read_title_for($tmdbId, $mediaType);
    }
    return function_exists('cache_read_title') ? cache_read_title($tmdbId) : null;
}

function scan_tv_apply_show(array &$job, array $item, array $cached): array
{
    $tmdbId = (int) ($cached['tmdb_id'] ?? 0);
    if ($tmdbId < 1) {
        return $item;
    }
    $partKey = scan_part_bundle_key($item);
    $existing = ($partKey !== '' && is_array($job['part_bundles'][$partKey] ?? null)) ? $job['part_bundles'][$partKey] : null;
    if (is_array($existing) && (int) ($existing['tmdb_id'] ?? 0) > 0) {
        return scan_part_apply_bundle($item, $existing);
    }
    $title = (string) ($item['title'] ?? '');
    $item['tmdb_id'] = $tmdbId;
    $item['status'] = 'matched';
    $item['poster_path'] = $cached['poster_path'] ?? null;
    $item = library_set_auto_title($item, (string) ($cached['title'] !== '' ? $cached['title'] : $title));
    if (!empty($cached['year'])) {
        $item['year'] = (int) $cached['year'];
    }
    $item['genres'] = cache_string_list($cached['genres'] ?? []);
    if (function_exists('library_reset_primary_genre')) {
        $item = library_reset_primary_genre($item);
    } elseif (function_exists('library_forget_primary_genre')) {
        $item = library_forget_primary_genre($item);
    }
    $item['media_type'] = 'tv';
    $showMeta = function_exists('tmdb_load_typed_title')
        ? tmdb_load_typed_title($tmdbId, 'tv', false)
        : (function_exists('cache_read_title_for') ? cache_read_title_for($tmdbId, 'tv') : (function_exists('cache_read_title') ? cache_read_title($tmdbId) : null));
    if (is_array($showMeta)) {
        $fromShow = trim((string) ($showMeta['overview'] ?? ''));
        if ($fromShow !== '') {
            $item['overview'] = $fromShow;
        }
        if (function_exists('tmdb_copy_rating')) {
            $item = tmdb_copy_rating($item, $showMeta);
        }
        if (function_exists('tmdb_copy_runtime')) {
            $item = tmdb_copy_runtime($item, $showMeta);
        }
    }
    $item['match_source'] = (string) ($item['match_source'] ?? 'direct');
    if ($item['match_source'] === 'none' || $item['match_source'] === '') {
        $item['match_source'] = 'direct';
    }
    $seasonKey = scan_tv_season_folder((string) ($item['path'] ?? ''));
    if ($seasonKey === '') {
        $seasonKey = scan_tv_show_folder((string) ($item['path'] ?? ''), $item) . '#s' . (string) ($item['season'] ?? '');
    }
    $cachedSeason = is_array($job['tv_seasons'][$seasonKey] ?? null) ? $job['tv_seasons'][$seasonKey] : null;
    if (is_array($cachedSeason) && isset($cachedSeason['season_number']) && $cachedSeason['season_number'] !== null) {
        $item['season'] = (int) $cachedSeason['season_number'];
    }
    if (function_exists('tmdb_enrich_item_episode')) {
        $item = tmdb_enrich_item_episode($item, $tmdbId);
    }
    $parsedSeason = isset($item['season']) ? (int) $item['season'] : null;
    $episode = isset($item['episode']) && $item['episode'] !== '' && $item['episode'] !== null ? (int) $item['episode'] : null;
    $episodeTitle = trim((string) ($item['episode_title'] ?? ''));
    $resolved = function_exists('tmdb_fetch_season') && $parsedSeason !== null
        && ($data = tmdb_fetch_season($tmdbId, $parsedSeason)) !== null
        && function_exists('tmdb_pick_season_episode')
        && tmdb_pick_season_episode($data, $episode, $episodeTitle) !== null;
    if (!$resolved && $seasonKey !== '' && !isset($job['tv_seasons'][$seasonKey]) && function_exists('grok_choose_season') && function_exists('tmdb_show_seasons')) {
        $chosen = grok_choose_season(
            (string) ($cached['title'] ?? $title),
            $seasonKey,
            $parsedSeason,
            (string) ($item['filename'] ?? ''),
            tmdb_show_seasons($tmdbId)
        );
        if (!isset($job['tv_seasons']) || !is_array($job['tv_seasons'])) {
            $job['tv_seasons'] = [];
        }
        $job['tv_seasons'][$seasonKey] = ['season_number' => $chosen];
        if ($chosen !== null) {
            $item['season'] = $chosen;
            if (function_exists('tmdb_enrich_item_episode')) {
                $item = tmdb_enrich_item_episode($item, $tmdbId);
            }
            if (function_exists('app_log')) {
                app_log('tmdb', 'Grok chose season ' . $chosen . ' for ' . $seasonKey);
            }
        }
    }
    if ($partKey !== '') {
        scan_part_remember($job, $item, false, false, $partKey);
    }
    return $item;
}

function scan_tv_backfill_show(array &$job, string $folder, ?int $tmdbId): void
{
    if ($folder === '') {
        return;
    }
    if ($tmdbId !== null && $tmdbId > 0) {
        $meta = function_exists('tmdb_load_typed_title')
            ? tmdb_load_typed_title($tmdbId, 'tv', true)
            : (function_exists('cache_read_title_for') ? cache_read_title_for($tmdbId, 'tv') : (function_exists('cache_read_title') ? cache_read_title($tmdbId) : null));
        if (!is_array($meta)) {
            $meta = ['tmdb_id' => $tmdbId, 'title' => '', 'year' => null, 'poster_path' => null, 'genres' => [], 'media_type' => 'tv'];
        }
        scan_tv_store_show($job, $folder, $meta);
        $job['tv_shows'][$folder]['via'] = 'grok';
    } else {
        if (!isset($job['tv_shows']) || !is_array($job['tv_shows'])) {
            $job['tv_shows'] = [];
        }
        $prev = is_array($job['tv_shows'][$folder] ?? null) ? $job['tv_shows'][$folder] : [];
        $job['tv_shows'][$folder] = $prev + ['tmdb_id' => 0, 'pending' => false, 'miss' => true];
    }
    $n = 0;
    foreach ($job['items'] as $i => $item) {
        if (!is_array($item)) {
            continue;
        }
        if (scan_tv_show_folder((string) ($item['path'] ?? ''), $item) !== $folder) {
            continue;
        }
        if ($tmdbId === null || $tmdbId < 1) {
            if (($item['status'] ?? '') !== 'matched') {
                $job['items'][$i]['status'] = 'unmatched';
                $job['items'][$i]['match_source'] = 'none';
            }
            continue;
        }
        $before = (string) ($item['status'] ?? '');
        $job['items'][$i] = scan_tv_apply_show($job, $item, $job['tv_shows'][$folder]);
        $job['items'][$i]['match_source'] = 'grok';
        if (($job['items'][$i]['status'] ?? '') === 'matched') {
            $job['found'] = (int) ($job['found'] ?? 0) + 1;
            if ($before !== 'matched') {
                $job['grok_matched'] = (int) ($job['grok_matched'] ?? 0) + 1;
            }
        }
        $n++;
    }
    if (function_exists('app_log')) {
        app_log('tmdb', 'Show ' . $folder . ' resolved to ' . (string) ($tmdbId ?? 'none') . ' for ' . $n . ' files.');
    }
}

function scan_queue_grok(array &$job, array $item, string $mode): void
{
    if (($item['id'] ?? '') === '') {
        return;
    }
    if (!isset($job['grok_queue']) || !is_array($job['grok_queue'])) {
        $job['grok_queue'] = [];
    }
    $job['grok_queue'][] = [
        'id' => (string) $item['id'],
        'mode' => $mode === 'verify' ? 'verify' : 'choose',
    ];
}

function scan_grok_pending(array $job): int
{
    $queue = is_array($job['grok_queue'] ?? null) ? $job['grok_queue'] : [];
    return max(0, count($queue) - (int) ($job['grok_index'] ?? 0));
}

function scan_grok_batch_size(): int
{
    return function_exists('grok_batch_size') ? grok_batch_size() : 25;
}

function scan_grok_on(): bool
{
    return function_exists('grok_live_enabled') && grok_live_enabled();
}

function scan_grok_batch_ready(array $job, bool $filesDone = false): bool
{
    if (!scan_grok_on()) {
        return false;
    }
    $pending = scan_grok_pending($job);
    if ($pending < 1) {
        return false;
    }
    if ($filesDone) {
        return true;
    }
    return $pending >= scan_grok_batch_size();
}

function scan_job_publish(array $job, array $extra = []): void
{
    $stopping = scan_cancelled() || !empty($job['cancel']);
    $files = $job['files'] ?? [];
    $total = is_array($files) ? count($files) : 0;
    $pending = (int) ($job['pending'] ?? 0);
    $found = (int) ($job['found'] ?? 0);
    $phase = (string) ($job['phase'] ?? 'lookup');
    $grokQueue = is_array($job['grok_queue'] ?? null) ? $job['grok_queue'] : [];
    $grokIndex = (int) ($job['grok_index'] ?? 0);
    $grokLeft = max(0, count($grokQueue) - $grokIndex);
    $pauseEach = function_exists('grok_dev_pause_each_batch') && grok_dev_pause_each_batch();
    $paused = !empty($job['wait_continue']) && !$stopping && $pauseEach;
    $catalog = scan_job_catalog($job);
    $noun = scan_catalog_label($catalog);
    $message = (string) ($job['message'] ?? '');
    if ($message === '') {
        if ($stopping) {
            $message = 'Stop requested. Saving ' . $noun . ' catalog…';
        } elseif ($phase === 'walk') {
            $message = 'Walking ' . $noun . ' folders…';
        } else {
            $message = scan_lookup_message($found, $pending, $catalog);
        }
    }
    scan_status_write(array_merge([
        'state' => 'running',
        'phase' => $stopping ? 'stopping' : $phase,
        'cancel_requested' => $stopping,
        'started_at' => $job['started_at'] ?? time(),
        'total' => $total,
        'pending' => $pending,
        'processed' => (int) ($job['index'] ?? 0),
        'lookups' => (int) ($job['lookups'] ?? 0),
        'matched' => $found,
        'found' => $found,
        'unmatched' => (int) ($job['unmatched'] ?? 0),
        'unidentified' => (int) ($job['unidentified'] ?? 0),
        'mode' => scan_normalize_mode((string) ($job['mode'] ?? 'retry')),
        'catalog' => $catalog,
        'lookup_targets' => scan_lookup_targets_from($job),
        'message' => $message,
        'paused' => $paused,
        'kind' => 'scan',
        'grok_queued' => count($grokQueue),
        'grok_attempted' => (int) ($job['grok_attempted'] ?? 0),
        'grok_matched' => (int) ($job['grok_matched'] ?? 0),
        'grok_cleared' => (int) ($job['grok_cleared'] ?? 0),
        'grok_skipped' => (int) ($job['grok_skipped'] ?? 0),
        'grok_left' => $grokLeft,
        'grok_enabled' => function_exists('grok_live_enabled') && grok_live_enabled(),
        'grok_pause' => $pauseEach,
    ], scan_grok_cost_fields($job), $extra));
}

function scan_job_begin(string $mode = 'retry', string $catalog = 'video', string $groupKey = ''): array
{
    cache_init();
    if (!cache_writable()) {
        throw new RuntimeException('cache/ is not writable. Grant the http user write access.');
    }

    $catalog = scan_catalog_normalize($catalog);
    if ($catalog === 'music') {
        throw new RuntimeException('Music scanning is not available yet.');
    }
    $mode = scan_normalize_mode($mode);
    $targets = scan_options_read($catalog);
    $title = scan_catalog_title($catalog);
    $noun = scan_catalog_label($catalog);
    scan_clear_cancel();
    $roots = settings_video_roots();
    if ($roots === []) {
        throw new RuntimeException('No video folders are configured. Add at least one in Config.');
    }

    $started = time();
    $scopeLabel = '';
    $scopeIds = null;
    if ($groupKey !== '') {
        if (!function_exists('catalog_find_group_by_id')) {
            require_once __DIR__ . '/catalog.php';
        }
        $scopeRecords = [];
        $scopeLibrary = cache_read_library();
        foreach (is_array($scopeLibrary['items'] ?? null) ? $scopeLibrary['items'] : [] as $scopeItem) {
            if (is_array($scopeItem)) {
                $scopeRecords[] = CatalogRecord::fromVideo($scopeItem);
            }
        }
        if (str_starts_with($groupKey, 'folder:')) {
            $scopeFolder = catalog_find_folder($scopeRecords, $groupKey);
            if ($scopeFolder === null) {
                throw new RuntimeException('That folder is not in the catalog.');
            }
            $scopeIds = [];
            foreach (catalog_folder_file_ids($scopeFolder) as $scopeFileId) {
                $scopeIds[$scopeFileId] = true;
            }
            $scopeLabel = trim((string) ($scopeFolder['label'] ?? ''));
            if ($scopeLabel === '') {
                $scopeLabel = 'folder';
            }
        } else {
            $scopeGroup = catalog_find_group_by_id($scopeRecords, $groupKey);
            if ($scopeGroup === null || !$scopeGroup->isSeries()) {
                throw new RuntimeException('That series is not in the catalog.');
            }
            $scopeIds = [];
            foreach ($scopeGroup->members as $member) {
                if ($member->id !== '') {
                    $scopeIds[$member->id] = true;
                }
            }
            $scopeLabel = $scopeGroup->head->seriesTitle !== '' ? $scopeGroup->head->seriesTitle : $scopeGroup->head->title;
        }
    }
    if (function_exists('app_log')) {
        app_log('scan', ($scopeLabel !== '' ? 'Re-scanning ' . $scopeLabel : $title . ' scan started')
            . ' (' . scan_options_summary($targets) . ').', [
            'mode' => $mode,
            'catalog' => $catalog,
            'lookup_targets' => $targets,
            'group' => $groupKey,
        ]);
    }
    scan_status_write([
        'state' => 'running',
        'phase' => 'walk',
        'started_at' => $started,
        'cancel_requested' => false,
        'total' => 0,
        'pending' => 0,
        'processed' => 0,
        'lookups' => 0,
        'matched' => 0,
        'found' => 0,
        'unmatched' => 0,
        'unidentified' => 0,
        'mode' => $mode,
        'catalog' => $catalog,
        'lookup_targets' => $targets,
        'paused' => false,
        'grok_queued' => 0,
        'grok_attempted' => 0,
        'grok_matched' => 0,
        'grok_cleared' => 0,
        'grok_skipped' => 0,
        'grok_left' => 0,
        'grok_batches' => 0,
        'grok_prompt_tokens' => 0,
        'grok_completion_tokens' => 0,
        'grok_cached_tokens' => 0,
        'grok_cost_usd' => 0.0,
        'grok_cost_label' => '$0.0000',
        'message' => $scopeLabel !== '' ? ('Re-scanning ' . $scopeLabel . '…') : ('Preparing ' . $noun . ' look-ups…'),
    ]);

    $absentRoots = [];
    $presentRoots = [];
    if (function_exists('source_presence_refresh')) {
        source_presence_refresh('video', $roots);
    }
    foreach ($roots as $root) {
        $norm = settings_normalize_path($root);
        $present = function_exists('source_is_present') ? source_is_present($root) : (is_dir($root) && is_readable($root));
        if (!$present) {
            $absentRoots[] = $norm;
            continue;
        }
        $presentRoots[] = $norm;
    }

    if ($presentRoots === [] && $absentRoots !== []) {
        $msg = 'All ' . $noun . ' sources are absent. Catalog unchanged.';
        scan_status_write([
            'state' => 'done',
            'phase' => 'done',
            'cancel_requested' => false,
            'started_at' => $started,
            'catalog' => $catalog,
            'lookup_targets' => $targets,
            'catalog_unchanged' => true,
            'message' => $msg,
        ]);
        if (function_exists('app_log')) {
            app_log('scan', $msg, ['absent' => $absentRoots]);
        }
        return scan_status_read();
    }

    $old = cache_read_library();
    $files = [];
    $pending = 0;
    $skipped = [];
    $scopedSeen = 0;
    $presentSet = array_fill_keys($presentRoots, true);
    foreach (is_array($old['items'] ?? null) ? $old['items'] : [] as $item) {
        if (!is_array($item) || (string) ($item['path'] ?? '') === '') {
            continue;
        }
        if (function_exists('library_item_physical') && library_item_physical($item)) {
            continue;
        }
        if ($scopeIds !== null && !isset($scopeIds[(string) ($item['id'] ?? '')])) {
            continue;
        }
        $scopedSeen++;
        $root = settings_normalize_path((string) ($item['root'] ?? ''));
        if ($root === '' || !isset($presentSet[$root])) {
            scan_skip_tally($skipped, 'absent');
            continue;
        }
        $full = function_exists('format_source_path') ? format_source_path($item) : '';
        if ($full === '' || !is_file($full)) {
            scan_skip_tally($skipped, 'missing');
            continue;
        }
        $file = scan_file_from_item($item);
        $file['mtime'] = (int) @filemtime($full);
        $file['size'] = (int) @filesize($full);
        $unchanged = (int) ($item['mtime'] ?? 0) === (int) $file['mtime']
            && (int) ($item['size'] ?? 0) === (int) $file['size'];
        if (!scan_file_needs_lookup($item, $unchanged, $targets)) {
            scan_skip_tally($skipped, scan_lookup_skip_reason($item, $targets));
            continue;
        }
        $files[] = $file;
        $pending++;
    }

    if ($files === []) {
        $msg = ($scopeLabel !== '' && $scopedSeen === 0)
            ? ('No catalog files were found in ' . $scopeLabel . '. Catalog unchanged.')
            : scan_empty_lookup_message($scopeLabel, $noun, $targets, $skipped);
        scan_status_write([
            'state' => 'done',
            'phase' => 'done',
            'cancel_requested' => false,
            'started_at' => $started,
            'catalog' => $catalog,
            'lookup_targets' => $targets,
            'catalog_unchanged' => true,
            'pending' => 0,
            'message' => $msg,
        ]);
        if (function_exists('app_log')) {
            app_log('scan', $msg, [
                'group' => $groupKey,
                'lookup_targets' => $targets,
                'skipped' => $skipped,
            ], 'warn');
        }
        return scan_status_read();
    }

    $folderScanService = '';
    if (str_starts_with($groupKey, 'folder:') && function_exists('catalog_folder_scan_service_for_rescan')) {
        $folderScanService = catalog_folder_scan_service_for_rescan($groupKey, $scopeLabel);
    } elseif (str_starts_with($groupKey, 'folder:') && strcasecmp($scopeLabel, 'RiffTrax') === 0) {
        $folderScanService = 'RiffTrax';
    } elseif (str_starts_with($groupKey, 'folder:') && function_exists('mst3k_folder_name') && mst3k_folder_name($scopeLabel)) {
        $folderScanService = 'MST3K';
    }

    $job = [
        'state' => 'running',
        'phase' => 'lookup',
        'mode' => $mode,
        'catalog' => $catalog,
        'lookup_targets' => $targets,
        'lookup_only' => true,
        'scope_group' => $groupKey,
        'scope_label' => $scopeLabel,
        'group_scan_service' => $folderScanService,
        'rifftrax_group' => strcasecmp($folderScanService, 'RiffTrax') === 0,
        'started_at' => $started,
        'roots' => $roots,
        'walked_roots' => [],
        'files' => $files,
        'index' => 0,
        'items' => [],
        'lookups' => 0,
        'found' => 0,
        'unmatched' => 0,
        'unidentified' => 0,
        'reused' => 0,
        'pending' => $pending,
        'grok_queue' => [],
        'grok_index' => 0,
        'grok_attempted' => 0,
        'grok_matched' => 0,
        'grok_cleared' => 0,
        'grok_skipped' => 0,
        'grok_batches' => 0,
        'grok_prompt_tokens' => 0,
        'grok_completion_tokens' => 0,
        'grok_cached_tokens' => 0,
        'grok_cost_usd' => 0.0,
        'tmdb_item' => 0,
        'tv_shows' => [],
        'wait_continue' => false,
        'message' => scan_lookup_message(0, $pending, $catalog),
    ];
    scan_job_write($job);
    scan_job_publish($job);
    if (function_exists('app_log')) {
        app_log('scan', 'Queued ' . $pending . ' ' . $noun . ' look-up' . ($pending === 1 ? '' : 's') . '.', [
            'files' => count($files),
            'pending' => $pending,
            'mode' => $mode,
        ]);
        if (strcasecmp($folderScanService, 'RiffTrax') === 0) {
            app_log('scan', $scopeLabel . ' re-scan uses the RiffTrax lookup service. A file that does not resolve is logged and left unmatched.');
        } elseif (strcasecmp($folderScanService, 'MST3K') === 0) {
            app_log('scan', $scopeLabel . ' re-scan uses the MST3K lookup service. A file that does not resolve is logged and left unmatched.');
        } elseif ($folderScanService !== '') {
            app_log('scan', $scopeLabel . ' re-scan uses the ' . $folderScanService . ' lookup service.');
        }
    }
    return scan_status_read();
}

/**
 * Look up one file on RiffTrax.
 * A direct slug hit is stored immediately. Catalog hits are queued for Grok
 * choose when Grok assistance is configured and the scan toggle is on,
 * including a single catalog hit. With Grok off, a confident catalog hit is
 * still stored and several catalog hits stay unmatched.
 * Returns null when RiffTrax has nothing, so the caller can try another source.
 *
 * @param array<string, mixed> $job
 * @param array<string, mixed> $item
 * @param array<string, mixed> $knownMatches
 */
function scan_take_rifftrax(array &$job, array $item, int $itemNo, string $filename, string $key, array &$knownMatches): ?array
{
    if (!function_exists('lookup_rifftrax_resolve')) {
        return null;
    }
    $title = trim((string) ($item['title'] ?? ''));
    $resolved = lookup_rifftrax_resolve($title, [
        'filename' => (string) ($item['filename'] ?? $filename),
        'path' => (string) ($item['path'] ?? ''),
        'official_only' => true,
    ]);
    $job['lookups'] = (int) ($job['lookups'] ?? 0) + 1;
    $status = (string) ($resolved['status'] ?? 'miss');
    $via = (string) ($resolved['via'] ?? 'none');
    $candidates = is_array($resolved['candidates'] ?? null) ? $resolved['candidates'] : [];
    if ($via === 'catalog' && $candidates !== [] && scan_grok_on()) {
        $item['status'] = 'unmatched';
        $item['match_source'] = 'none';
        $item['lookup_source'] = 'RiffTrax';
        $item['lookup_candidates'] = $candidates;
        $item['tmdb_candidates'] = [];
        $item['catalog_query'] = $title;
        $job['unmatched'] = (int) ($job['unmatched'] ?? 0) + 1;
        $item['part_bundle'] = scan_part_bundle_key($item);
        scan_part_remember($job, $item, true);
        scan_queue_grok($job, $item, 'choose');
        if (function_exists('app_log')) {
            app_log('rifftrax', 'RiffTrax item ' . $itemNo . ' catalog search queued for Grok. file=' . $filename);
        }
        return $item;
    }
    if ($status === 'matched' && ($resolved['metadata'] ?? null) instanceof VideoMetadata) {
        $item = lookup_apply_metadata($item, $resolved['metadata'], 'rifftrax');
        if (function_exists('app_log')) {
            $storedYear = isset($item['year']) && is_numeric($item['year']) ? (string) (int) $item['year'] : '-';
            app_log(
                'rifftrax',
                'RiffTrax item ' . $itemNo . ' stored ' . (string) ($item['lookup_id'] ?? '')
                . ' "' . (string) ($item['display_title'] ?? $item['title'] ?? '') . '"'
                . ' year=' . $storedYear
                . ' file=' . $filename
            );
        }
        $knownMatches[$key] = $item;
        if (!empty($item['display_title'])) {
            $knownMatches[scan_match_key((string) $item['display_title'], $item['year'] ?? null)] = $item;
        }
        scan_part_remember($job, $item);
        $job['found'] = (int) ($job['found'] ?? 0) + 1;
        return $item;
    }
    if ($status === 'ambiguous') {
        $item['status'] = 'unmatched';
        $item['match_source'] = 'none';
        $item['lookup_source'] = 'RiffTrax';
        $item['lookup_candidates'] = $candidates;
        $item['tmdb_candidates'] = [];
        $job['unmatched'] = (int) ($job['unmatched'] ?? 0) + 1;
        $item['part_bundle'] = scan_part_bundle_key($item);
        scan_part_remember($job, $item, true);
        if ($via === 'catalog') {
            if (function_exists('app_log')) {
                app_log('rifftrax', 'RiffTrax item ' . $itemNo . ' catalog search left unmatched; Grok is off. file=' . $filename);
            }
            return $item;
        }
        scan_queue_grok($job, $item, 'choose');
        if (function_exists('app_log')) {
            app_log('rifftrax', 'RiffTrax item ' . $itemNo . ' has several matches; queued for Grok. file=' . $filename);
        }
        return $item;
    }
    if (function_exists('app_log')) {
        app_log('rifftrax', 'RiffTrax item ' . $itemNo . ' no match for "' . $title . '" file=' . $filename);
    }
    return null;
}

/**
 * Match one file during a RiffTrax folder re-scan.
 * Search matches Match title. One exact or title-close hit is stored.
 * Otherwise Grok chooses when it is configured. A file that still has no
 * title is left unmatched and logged. This does not open the match page,
 * queue a Grok batch, or try TMDB.
 *
 * @param array<string, mixed> $job
 * @param array<string, mixed> $item
 * @param array<string, mixed> $knownMatches
 * @return array<string, mixed>
 */
function scan_take_rifftrax_group(array &$job, array $item, int $itemNo, string $filename, string $key, array &$knownMatches): array
{
    $title = trim((string) ($item['title'] ?? ''));
    $service = function_exists('lookup_service') ? lookup_service('RiffTrax') : null;
    $context = [
        'filename' => (string) ($item['filename'] ?? $filename),
        'path' => (string) ($item['path'] ?? ''),
    ];
    $hits = [];
    $via = 'none';
    if ($service instanceof RiffTraxVideoLookupService && $title !== '') {
        $hits = $service->search($title, null, 12, $context);
        $via = $service->lastVia();
    }
    $rows = function_exists('lookup_candidate_rows') ? lookup_candidate_rows($hits) : [];
    $job['lookups'] = (int) ($job['lookups'] ?? 0) + 1;
    if (function_exists('app_log')) {
        app_log('rifftrax', 'RiffTrax search for "' . $title . '" via ' . $via
            . ' returned ' . count($rows) . ' title(s). file=' . $filename);
    }

    if ($service instanceof RiffTraxVideoLookupService && $hits !== []) {
        $directContext = $context;
        $directContext['hits'] = $hits;
        $direct = $service->lookup($title, null, $directContext);
        if ($direct instanceof VideoMetadata && function_exists('lookup_apply_metadata')) {
            $item = lookup_apply_metadata($item, $direct, 'rifftrax');
            if (function_exists('app_log')) {
                $storedYear = isset($item['year']) && is_numeric($item['year']) ? (string) (int) $item['year'] : '-';
                app_log(
                    'rifftrax',
                    'RiffTrax item ' . $itemNo . ' stored ' . (string) ($item['lookup_id'] ?? '')
                    . ' "' . (string) ($item['display_title'] ?? $item['title'] ?? '') . '"'
                    . ' year=' . $storedYear
                    . ' file=' . $filename
                );
            }
            return scan_rifftrax_group_keep($job, $item, $key, $knownMatches);
        }
    }

    if ($rows === []) {
        return scan_rifftrax_group_fail($job, $item, $rows, $filename, 'no RiffTrax title for "' . $title . '"');
    }

    if (!function_exists('grok_resolve_available')) {
        require_once __DIR__ . '/grok.php';
    }
    if (!function_exists('grok_resolve_available') || !grok_resolve_available()) {
        return scan_rifftrax_group_fail(
            $job,
            $item,
            $rows,
            $filename,
            'Grok is not configured, so ' . count($rows) . ' title(s) for "' . $title . '" were not sent'
        );
    }

    if (function_exists('app_log')) {
        app_log('grok', 'Asking Grok to choose among ' . count($rows) . ' RiffTrax title(s) for "' . $title . '" via ' . $via . '. file=' . $filename);
    }
    $job['grok_attempted'] = (int) ($job['grok_attempted'] ?? 0) + 1;
    $choice = function_exists('grok_choose_for_item') ? grok_choose_for_item($item, $rows, $title) : null;
    if (is_array($choice) && $service instanceof RiffTraxVideoLookupService) {
        $picked = $service->fetch((string) $choice['id']);
        if ($picked instanceof VideoMetadata && function_exists('lookup_apply_metadata')) {
            $item = lookup_apply_metadata($item, $picked, 'grok');
            if (function_exists('app_log')) {
                app_log('grok', 'Grok chose RiffTrax "' . $picked->title . '" for ' . $filename . '.', [
                    'lookup_id' => $picked->lookupId,
                    'item' => $itemNo,
                ]);
            }
            return scan_rifftrax_group_keep($job, $item, $key, $knownMatches);
        }
        return scan_rifftrax_group_fail(
            $job,
            $item,
            $rows,
            $filename,
            'Grok chose a title for "' . $title . '" but the RiffTrax record could not be loaded'
        );
    }

    return scan_rifftrax_group_fail(
        $job,
        $item,
        $rows,
        $filename,
        'Grok could not choose among ' . count($rows) . ' title(s) for "' . $title . '"'
    );
}

/**
 * @param array<string, mixed> $job
 * @param array<string, mixed> $item
 * @param array<string, mixed> $knownMatches
 * @return array<string, mixed>
 */
function scan_rifftrax_group_keep(array &$job, array $item, string $key, array &$knownMatches): array
{
    $knownMatches[$key] = $item;
    if (!empty($item['display_title'])) {
        $knownMatches[scan_match_key((string) $item['display_title'], $item['year'] ?? null)] = $item;
    }
    scan_part_remember($job, $item);
    $job['found'] = (int) ($job['found'] ?? 0) + 1;
    if (($item['match_source'] ?? '') === 'grok') {
        $job['grok_matched'] = (int) ($job['grok_matched'] ?? 0) + 1;
    }
    return $item;
}

/**
 * @param array<string, mixed> $job
 * @param array<string, mixed> $item
 * @param list<array<string, mixed>> $rows
 * @return array<string, mixed>
 */
function scan_rifftrax_group_fail(array &$job, array $item, array $rows, string $filename, string $reason): array
{
    if (function_exists('app_log')) {
        app_log('rifftrax', 'RiffTrax group match failed for ' . $filename . ': ' . $reason . '.', [], 'warn');
    }
    $item['status'] = 'unmatched';
    $item['match_source'] = 'none';
    $item['lookup_source'] = 'RiffTrax';
    $item['lookup_candidates'] = $rows;
    $item['tmdb_candidates'] = [];
    $job['unmatched'] = (int) ($job['unmatched'] ?? 0) + 1;
    $item['part_bundle'] = scan_part_bundle_key($item);
    scan_part_remember($job, $item, true);
    return $item;
}

/**
 * Look up one identified file on MST3K.
 * A direct /mst3k-{slug} hit is stored immediately. Catalog hits are queued
 * for Grok only when the scan toggle is on. With Grok off, a close catalog
 * title is still stored and a partial hit stays unmatched.
 * Returns null when MST3K has nothing, so the caller can try another source.
 *
 * @param array<string, mixed> $job
 * @param array<string, mixed> $item
 * @param array<string, mixed> $knownMatches
 */
function scan_take_mst3k(array &$job, array $item, int $itemNo, string $filename, string $key, array &$knownMatches): ?array
{
    if (!function_exists('lookup_mst3k_resolve')) {
        return null;
    }
    $title = trim((string) ($item['title'] ?? ''));
    $resolved = lookup_mst3k_resolve($title, [
        'filename' => (string) ($item['filename'] ?? $filename),
        'path' => (string) ($item['path'] ?? ''),
        'official_only' => true,
    ]);
    $job['lookups'] = (int) ($job['lookups'] ?? 0) + 1;
    $status = (string) ($resolved['status'] ?? 'miss');
    $via = (string) ($resolved['via'] ?? 'none');
    $candidates = is_array($resolved['candidates'] ?? null) ? $resolved['candidates'] : [];
    if ($via === 'catalog' && $candidates !== [] && scan_grok_on()) {
        $item['status'] = 'unmatched';
        $item['match_source'] = 'none';
        $item['lookup_source'] = 'MST3K';
        $item['lookup_candidates'] = $candidates;
        $item['tmdb_candidates'] = [];
        $item['catalog_query'] = $title;
        $job['unmatched'] = (int) ($job['unmatched'] ?? 0) + 1;
        $item['part_bundle'] = scan_part_bundle_key($item);
        scan_part_remember($job, $item, true);
        scan_queue_grok($job, $item, 'choose');
        if (function_exists('app_log')) {
            app_log('mst3k', 'MST3K item ' . $itemNo . ' catalog search queued for Grok. file=' . $filename);
        }
        return $item;
    }
    if ($status === 'matched' && ($resolved['metadata'] ?? null) instanceof VideoMetadata) {
        $item = lookup_apply_metadata($item, $resolved['metadata'], 'mst3k');
        if (function_exists('app_log')) {
            $storedYear = isset($item['year']) && is_numeric($item['year']) ? (string) (int) $item['year'] : '-';
            app_log(
                'mst3k',
                'MST3K item ' . $itemNo . ' stored ' . (string) ($item['lookup_id'] ?? '')
                . ' "' . (string) ($item['display_title'] ?? $item['title'] ?? '') . '"'
                . ' year=' . $storedYear
                . ' file=' . $filename
            );
        }
        $knownMatches[$key] = $item;
        if (!empty($item['display_title'])) {
            $knownMatches[scan_match_key((string) $item['display_title'], $item['year'] ?? null)] = $item;
        }
        scan_part_remember($job, $item);
        $job['found'] = (int) ($job['found'] ?? 0) + 1;
        return $item;
    }
    if ($status === 'ambiguous') {
        $item['status'] = 'unmatched';
        $item['match_source'] = 'none';
        $item['lookup_source'] = 'MST3K';
        $item['lookup_candidates'] = $candidates;
        $item['tmdb_candidates'] = [];
        $job['unmatched'] = (int) ($job['unmatched'] ?? 0) + 1;
        $item['part_bundle'] = scan_part_bundle_key($item);
        scan_part_remember($job, $item, true);
        if ($via === 'catalog') {
            if (function_exists('app_log')) {
                app_log('mst3k', 'MST3K item ' . $itemNo . ' catalog search left unmatched; Grok is off. file=' . $filename);
            }
            return $item;
        }
        scan_queue_grok($job, $item, 'choose');
        if (function_exists('app_log')) {
            app_log('mst3k', 'MST3K item ' . $itemNo . ' has several matches; queued for Grok. file=' . $filename);
        }
        return $item;
    }
    if (function_exists('app_log')) {
        app_log('mst3k', 'MST3K item ' . $itemNo . ' no match for "' . $title . '" file=' . $filename);
    }
    return null;
}

/**
 * Match one file during an MST3K folder re-scan.
 * Search matches Match title. One exact or title-close hit is stored.
 * Otherwise Grok chooses when it is configured. A file that still has no
 * title is left unmatched and logged. This does not open the match page,
 * queue a Grok batch, or try TMDB.
 *
 * @param array<string, mixed> $job
 * @param array<string, mixed> $item
 * @param array<string, mixed> $knownMatches
 * @return array<string, mixed>
 */
function scan_take_mst3k_group(array &$job, array $item, int $itemNo, string $filename, string $key, array &$knownMatches): array
{
    $title = trim((string) ($item['title'] ?? ''));
    $service = function_exists('lookup_service') ? lookup_service('MST3K') : null;
    $context = [
        'filename' => (string) ($item['filename'] ?? $filename),
        'path' => (string) ($item['path'] ?? ''),
    ];
    $hits = [];
    $via = 'none';
    if ($service instanceof Mst3kVideoLookupService && $title !== '') {
        $hits = $service->search($title, null, 12, $context);
        $via = $service->lastVia();
    }
    $rows = function_exists('lookup_candidate_rows') ? lookup_candidate_rows($hits) : [];
    $job['lookups'] = (int) ($job['lookups'] ?? 0) + 1;
    if (function_exists('app_log')) {
        app_log('mst3k', 'MST3K search for "' . $title . '" via ' . $via
            . ' returned ' . count($rows) . ' title(s). file=' . $filename);
    }

    if ($service instanceof Mst3kVideoLookupService && $hits !== []) {
        $directContext = $context;
        $directContext['hits'] = $hits;
        $direct = $service->lookup($title, null, $directContext);
        if ($direct instanceof VideoMetadata && function_exists('lookup_apply_metadata')) {
            $item = lookup_apply_metadata($item, $direct, 'mst3k');
            if (function_exists('app_log')) {
                $storedYear = isset($item['year']) && is_numeric($item['year']) ? (string) (int) $item['year'] : '-';
                app_log(
                    'mst3k',
                    'MST3K item ' . $itemNo . ' stored ' . (string) ($item['lookup_id'] ?? '')
                    . ' "' . (string) ($item['display_title'] ?? $item['title'] ?? '') . '"'
                    . ' year=' . $storedYear
                    . ' file=' . $filename
                );
            }
            return scan_rifftrax_group_keep($job, $item, $key, $knownMatches);
        }
    }

    if ($rows === []) {
        return scan_mst3k_group_fail($job, $item, $rows, $filename, 'no MST3K title for "' . $title . '"');
    }

    if (!function_exists('grok_resolve_available')) {
        require_once __DIR__ . '/grok.php';
    }
    if (!function_exists('grok_resolve_available') || !grok_resolve_available()) {
        return scan_mst3k_group_fail(
            $job,
            $item,
            $rows,
            $filename,
            'Grok is not configured, so ' . count($rows) . ' title(s) for "' . $title . '" were not sent'
        );
    }

    if (function_exists('app_log')) {
        app_log('grok', 'Asking Grok to choose among ' . count($rows) . ' MST3K title(s) for "' . $title . '" via ' . $via . '. file=' . $filename);
    }
    $job['grok_attempted'] = (int) ($job['grok_attempted'] ?? 0) + 1;
    $choice = function_exists('grok_choose_for_item') ? grok_choose_for_item($item, $rows, $title) : null;
    if (is_array($choice) && $service instanceof Mst3kVideoLookupService) {
        $picked = $service->fetch((string) $choice['id']);
        if ($picked instanceof VideoMetadata && function_exists('lookup_apply_metadata')) {
            $item = lookup_apply_metadata($item, $picked, 'grok');
            if (function_exists('app_log')) {
                app_log('grok', 'Grok chose MST3K "' . $picked->title . '" for ' . $filename . '.', [
                    'lookup_id' => $picked->lookupId,
                    'item' => $itemNo,
                ]);
            }
            return scan_rifftrax_group_keep($job, $item, $key, $knownMatches);
        }
        return scan_mst3k_group_fail(
            $job,
            $item,
            $rows,
            $filename,
            'Grok chose a title for "' . $title . '" but the MST3K record could not be loaded'
        );
    }

    return scan_mst3k_group_fail(
        $job,
        $item,
        $rows,
        $filename,
        'Grok could not choose among ' . count($rows) . ' title(s) for "' . $title . '"'
    );
}

/**
 * @param array<string, mixed> $job
 * @param array<string, mixed> $item
 * @param list<array<string, mixed>> $rows
 * @return array<string, mixed>
 */
function scan_mst3k_group_fail(array &$job, array $item, array $rows, string $filename, string $reason): array
{
    if (function_exists('app_log')) {
        app_log('mst3k', 'MST3K group match failed for ' . $filename . ': ' . $reason . '.', [], 'warn');
    }
    $item['status'] = 'unmatched';
    $item['match_source'] = 'none';
    $item['lookup_source'] = 'MST3K';
    $item['lookup_candidates'] = $rows;
    $item['tmdb_candidates'] = [];
    $job['unmatched'] = (int) ($job['unmatched'] ?? 0) + 1;
    $item['part_bundle'] = scan_part_bundle_key($item);
    scan_part_remember($job, $item, true);
    return $item;
}

function scan_job_process_file(array &$job, array $file, array $oldByPath, array &$knownMatches, bool $skipLookup): bool
{
    $path = (string) ($file['path'] ?? '');
    $root = (string) ($file['root'] ?? '');
    $mode = scan_normalize_mode((string) ($job['mode'] ?? 'retry'));
    $targets = scan_lookup_targets_from($job);
    $prev = $oldByPath[$root . "\n" . $path] ?? $oldByPath[$path] ?? null;
    $unchanged = $prev
        && (int) ($prev['mtime'] ?? 0) === (int) ($file['mtime'] ?? 0)
        && (int) ($prev['size'] ?? 0) === (int) ($file['size'] ?? 0);
    $needsLookup = scan_file_needs_lookup($prev, $unchanged, $targets);

    if ($prev && (!$needsLookup || $skipLookup)) {
        $kept = library_carry_file($prev, $file);
        $job['items'][] = $kept;
        $job['reused'] = (int) $job['reused'] + 1;
        scan_tally_status($job, library_item_status($kept));
        return false;
    }

    $category = settings_category_for_root($root);
    $parsed = scan_parse_path($root, $path, $category);
    $title = $parsed['title'] !== '' ? $parsed['title'] : strip_extension((string) ($file['filename'] ?? ''));
    $year = $parsed['year'];
    $key = scan_match_key($title, $year);

    $sameParse = $prev
        && ($prev['title'] ?? '') === $title
        && (($prev['year'] ?? null) === $year)
        && ($prev['status'] ?? '') === 'matched'
        && !empty($prev['tmdb_id']);

    $item = [
        'id' => cache_item_id($path, $root),
        'root' => $root,
        'path' => $path,
        'filename' => $file['filename'] ?? '',
        'mtime' => (int) ($file['mtime'] ?? 0),
        'size' => (int) ($file['size'] ?? 0),
        'title' => $title,
        'year' => $year,
        'season' => $parsed['season'],
        'episode' => $parsed['episode'],
        'kind' => (string) ($parsed['kind'] ?? 'movie'),
        'grouped' => library_item_kind(['kind' => (string) ($parsed['kind'] ?? 'movie')]) === 'show' || !empty($parsed['grouped']),
        'episode_title' => (string) ($parsed['episode_title'] ?? ''),
        'part' => (string) ($parsed['part'] ?? ''),
        'category' => $category,
        'tmdb_id' => null,
        'status' => 'unidentified',
        'poster_path' => null,
        'display_title' => $title,
        'match_source' => 'none',
        'genres' => [],
    ];
    if (($parsed['lookup_source'] ?? '') === 'RiffTrax' || ($parsed['lookup_source'] ?? '') === 'MST3K') {
        $item['lookup_source'] = (string) $parsed['lookup_source'];
    }
    if ($prev) {
        if (array_key_exists('overview', $prev) && is_string($prev['overview'])) {
            $item['overview'] = $prev['overview'];
        }
        if (isset($prev['vote_average']) && is_numeric($prev['vote_average'])) {
            $item['vote_average'] = (float) $prev['vote_average'];
            if (isset($prev['vote_count']) && is_numeric($prev['vote_count'])) {
                $item['vote_count'] = max(0, (int) $prev['vote_count']);
            }
        }
        if (isset($prev['runtime']) && is_numeric($prev['runtime']) && (int) $prev['runtime'] > 0) {
            $item['runtime'] = (int) $prev['runtime'];
        }
        if (!empty($prev['genres']) && is_array($prev['genres'])) {
            $item['genres'] = cache_string_list($prev['genres']);
            if (function_exists('library_primary_genre')) {
                $keptPrimary = library_primary_genre($prev);
                if ($keptPrimary !== '') {
                    $item['primary_genre'] = $keptPrimary;
                }
            }
        }
        if (library_has_custom_title($prev)) {
            $item['display_title'] = (string) $prev['display_title'];
            $item['title_source'] = 'user';
        }
        if (library_has_custom_episode_title($prev)) {
            $item['episode_title'] = (string) ($prev['episode_title'] ?? '');
            $item['episode_title_source'] = 'user';
        }
        if (library_item_hidden($prev)) {
            $item['hidden'] = true;
        }
        if (library_has_user_kind($prev)) {
            $item['kind'] = library_item_kind($prev);
            $item['kind_source'] = 'user';
            if (!empty($prev['title'])) {
                $item['title'] = (string) $prev['title'];
            }
        }
        if (library_has_user_grouped($prev) && library_item_kind($item) !== 'show') {
            $item['grouped'] = library_item_grouped($prev);
            $item['grouped_source'] = 'user';
        } elseif (library_item_kind($item) === 'show') {
            $item['grouped'] = true;
        }
        if (trim((string) ($prev['scan_service'] ?? '')) !== '') {
            $item['scan_service'] = (string) $prev['scan_service'];
        }
    }

    $groupService = trim((string) ($job['group_scan_service'] ?? ''));
    $groupRiff = strcasecmp($groupService, 'RiffTrax') === 0;
    $groupMst = strcasecmp($groupService, 'MST3K') === 0;
    if ($groupService !== '') {
        $item['scan_service'] = $groupService;
    } elseif (function_exists('catalog_item_scan_service')) {
        $resolvedService = catalog_item_scan_service($item);
        if ($resolvedService !== '') {
            $item['scan_service'] = $resolvedService;
        }
    }

    $partKey = scan_part_bundle_key($item);
    $partBundle = ($partKey !== '' && is_array($job['part_bundles'][$partKey] ?? null)) ? $job['part_bundles'][$partKey] : null;
    if (is_array($partBundle)) {
        $item = scan_part_apply_bundle($item, $partBundle);
        $job['items'][] = $item;
        if (($item['status'] ?? '') === 'matched') {
            $job['found'] = (int) $job['found'] + 1;
            if (($item['match_source'] ?? '') === 'grok') {
                $job['grok_matched'] = (int) ($job['grok_matched'] ?? 0) + 1;
            }
        }
        return false;
    }

    $fileService = function_exists('catalog_scan_service_keep_value')
        ? catalog_scan_service_keep_value($item['scan_service'] ?? '')
        : trim((string) ($item['scan_service'] ?? ''));
    $fileRiff = strcasecmp($fileService, 'RiffTrax') === 0;
    $fileMst = strcasecmp($fileService, 'MST3K') === 0;
    $fileForceTmdb = strcasecmp($fileService, 'TMDB') === 0
        && function_exists('catalog_file_folder_saved_service')
        && strcasecmp(catalog_file_folder_saved_service($item), 'TMDB') === 0;
    $parsedLookup = (string) ($item['lookup_source'] ?? '');
    $useFileRiff = $fileRiff && !$groupRiff && !$groupMst && $parsedLookup !== 'RiffTrax';
    $useFileMst = $fileMst && !$groupMst && !$groupRiff && $parsedLookup !== 'MST3K';
    $isMst = $parsedLookup === 'MST3K';
    $isRiff = $parsedLookup === 'RiffTrax';
    if (strcasecmp($groupService, 'TMDB') === 0 || $fileForceTmdb) {
        unset($item['lookup_source']);
        $isMst = false;
        $isRiff = false;
    }
    $source = null;
    if ($sameParse && !$groupRiff && !$useFileRiff && !$groupMst && !$useFileMst && !$isMst) {
        $source = $prev;
    } elseif (isset($knownMatches[$key])) {
        $source = $knownMatches[$key];
    }

    if (!$groupRiff && !$useFileRiff && !$groupMst && !$useFileMst && !$isMst && $source && !empty($source['tmdb_id'])) {
        $tmdbId = (int) $source['tmdb_id'];
        $meta = scan_cached_title($item, $source, $tmdbId);
        if ($meta === null && ($source['status'] ?? '') === 'matched') {
            $meta = [
                'tmdb_id' => $tmdbId,
                'title' => (string) ($source['display_title'] ?? $source['title'] ?? $title),
                'year' => $source['year'] ?? $year,
                'overview' => '',
                'poster_path' => $source['poster_path'] ?? null,
                'cast' => [],
                'genres' => $source['genres'] ?? [],
            ];
        }
        if ($meta !== null) {
            $item['tmdb_id'] = $tmdbId;
            $item['status'] = 'matched';
            $item['poster_path'] = $meta['poster_path'] ?? $source['poster_path'] ?? null;
            $item = library_set_auto_title($item, (string) ($meta['title'] ?? $source['display_title'] ?? $title));
            if (!empty($meta['year'])) {
                $item['year'] = (int) $meta['year'];
            }
            $item['genres'] = cache_string_list($meta['genres'] ?? $source['genres'] ?? []);
            if (function_exists('library_reset_primary_genre')) {
                $item = library_reset_primary_genre($item);
            } elseif (function_exists('library_forget_primary_genre')) {
                $item = library_forget_primary_genre($item);
            }
            $fromMeta = trim((string) ($meta['overview'] ?? ''));
            if ($fromMeta !== '') {
                $item['overview'] = $fromMeta;
            }
            if (function_exists('tmdb_copy_rating')) {
                $item = tmdb_copy_rating($item, $meta);
            }
            if (function_exists('tmdb_copy_runtime')) {
                $item = tmdb_copy_runtime($item, $meta);
            }
            if (!empty($meta['media_type']) && is_string($meta['media_type'])) {
                $item['media_type'] = $meta['media_type'];
            }
            $item['match_source'] = (($source['match_source'] ?? '') === 'grok') ? 'grok' : 'direct';
            unset(
                $item['lookup_source'],
                $item['lookup_id'],
                $item['detail_url'],
                $item['original_year'],
                $item['lookup_candidates']
            );
            if (function_exists('tmdb_enrich_item_episode')) {
                $item = tmdb_enrich_item_episode($item, $tmdbId);
            }
            $showFolderEarly = '';
            if (function_exists('search_query_tv_folders')) {
                $showFolderEarly = (string) (search_query_tv_folders($path)['show'] ?? '');
            }
            if ($showFolderEarly !== '') {
                if (!isset($job['tv_shows']) || !is_array($job['tv_shows'])) {
                    $job['tv_shows'] = [];
                }
                $job['tv_shows'][$showFolderEarly] = [
                    'tmdb_id' => $tmdbId,
                    'title' => (string) ($meta['title'] ?? $source['display_title'] ?? $title),
                    'year' => $meta['year'] ?? null,
                    'poster_path' => $meta['poster_path'] ?? $source['poster_path'] ?? null,
                    'genres' => cache_string_list($meta['genres'] ?? $source['genres'] ?? []),
                ];
                if (($source['match_source'] ?? '') === 'grok') {
                    $job['tv_shows'][$showFolderEarly]['via'] = 'grok';
                }
            }
            $knownMatches[$key] = $item;
            scan_part_remember($job, $item);
            $job['items'][] = $item;
            $job['found'] = (int) $job['found'] + 1;
            if (($item['match_source'] ?? '') === 'grok') {
                $job['grok_matched'] = (int) ($job['grok_matched'] ?? 0) + 1;
            }
            return false;
        }
    }

    $copiedLookup = is_array($source) ? (string) ($source['lookup_source'] ?? '') : '';
    $copyRiff = $copiedLookup === 'RiffTrax' && !$groupMst && !$fileMst && !$isMst;
    $copyMst = $copiedLookup === 'MST3K' && ($groupMst || $fileMst || $isMst) && !$groupRiff && !$fileRiff;
    if (!$fileForceTmdb && strcasecmp($groupService, 'TMDB') !== 0
        && is_array($source) && ($copyRiff || $copyMst) && (string) ($source['lookup_id'] ?? '') !== ''
        && function_exists('lookup_copy_site_item')) {
        $item = lookup_copy_site_item($item, $source);
        $knownMatches[$key] = $item;
        scan_part_remember($job, $item);
        $job['items'][] = $item;
        $job['found'] = (int) $job['found'] + 1;
        if (($item['match_source'] ?? '') === 'grok') {
            $job['grok_matched'] = (int) ($job['grok_matched'] ?? 0) + 1;
        }
        return false;
    }

    if ($skipLookup || !$needsLookup || !function_exists('curl_init') || (!$isRiff && !$groupRiff && !$isMst && !$groupMst && !$fileMst && !tmdb_has_key())) {
        $item['status'] = 'unidentified';
        $item['match_source'] = 'none';
        scan_tally_status($job, 'unidentified');
        $job['items'][] = $item;
        return false;
    }

    if (function_exists('grok_live_enabled')) {
        grok_live_enabled();
    }

    $filename = (string) ($file['filename'] ?? $path);
    $job['tmdb_item'] = (int) ($job['tmdb_item'] ?? 0) + 1;
    $itemNo = (int) $job['tmdb_item'];
    if (function_exists('tmdb_scan_item_begin')) {
        tmdb_scan_item_begin($itemNo, $filename, $path);
    }
    if (function_exists('app_log')) {
        if ($isMst || $groupMst || $useFileMst) {
            app_log('mst3k', 'MST3K item ' . $itemNo . ': ' . $filename);
        } elseif ($isRiff || $groupRiff || $useFileRiff) {
            app_log('rifftrax', 'RiffTrax item ' . $itemNo . ': ' . $filename);
        } else {
            app_log('tmdb', 'TMDB item ' . $itemNo . ': ' . $filename);
        }
    }
    $showFolder = '';
    if (function_exists('search_query_tv_folders') && (($item['kind'] ?? '') === 'show' || (function_exists('search_query_path_is_tv') && search_query_path_is_tv($path, tmdb_search_meta_from_item($item))))) {
        $folders = search_query_tv_folders($path);
        $showFolder = (string) ($folders['show'] ?? '');
    }
    $cachedShow = ($showFolder !== '' && is_array($job['tv_shows'][$showFolder] ?? null))
        ? $job['tv_shows'][$showFolder]
        : null;
    if (is_array($cachedShow) && !empty($cachedShow['tmdb_id'])) {
        $item = scan_tv_apply_show($job, $item, $cachedShow);
        $viaGrok = (($cachedShow['via'] ?? '') === 'grok');
        $item['match_source'] = $viaGrok ? 'grok' : 'direct';
        if (function_exists('app_log')) {
            app_log('tmdb', 'TMDB item ' . $itemNo . ' reusing show ' . (int) $cachedShow['tmdb_id'] . ' from ' . $showFolder . ' file=' . $filename);
        }
        $knownMatches[$key] = $item;
        scan_part_remember($job, $item);
        $job['found'] = (int) $job['found'] + 1;
        if ($viaGrok) {
            $job['grok_matched'] = (int) ($job['grok_matched'] ?? 0) + 1;
        }
        $job['items'][] = $item;
        if (function_exists('tmdb_scan_item_end')) {
            tmdb_scan_item_end();
        }
        return true;
    }
    if (is_array($cachedShow) && (!empty($cachedShow['pending']) || !empty($cachedShow['miss']))) {
        $item['show_folder'] = $showFolder;
        $item['tmdb_candidates'] = is_array($cachedShow['candidates'] ?? null) ? $cachedShow['candidates'] : [];
        $item['status'] = !empty($cachedShow['miss']) ? 'unmatched' : 'unidentified';
        $item['match_source'] = 'none';
        if (function_exists('app_log')) {
            app_log('tmdb', 'TMDB item ' . $itemNo . ' waiting on one show choice for ' . $showFolder . ' file=' . $filename);
        }
        $job['items'][] = $item;
        if (function_exists('tmdb_scan_item_end')) {
            tmdb_scan_item_end();
        }
        return true;
    }
    try {
        $lookupFile = $filename;
        if (function_exists('parse_named_part')) {
            $namedLookup = parse_named_part($filename);
            if ($namedLookup !== null && $namedLookup['stem'] !== '') {
                $ext = pathinfo($filename, PATHINFO_EXTENSION);
                $lookupFile = $namedLookup['stem'] . ($ext !== '' ? ('.' . $ext) : '');
            }
        }
        if ($groupRiff || $useFileRiff) {
            $job['items'][] = scan_take_rifftrax_group($job, $item, $itemNo, $filename, $key, $knownMatches);
            return true;
        }
        if ($groupMst || $useFileMst) {
            $job['items'][] = scan_take_mst3k_group($job, $item, $itemNo, $filename, $key, $knownMatches);
            return true;
        }
        if ($groupService === '' && $fileService !== '' && !$fileRiff && !$fileMst && strcasecmp($fileService, 'TMDB') !== 0) {
            if (function_exists('app_log')) {
                app_log('scan', 'Scan service "' . $fileService . '" has no lookup yet. file=' . $filename, [], 'warn');
            }
            $item['status'] = 'unmatched';
            $item['match_source'] = 'none';
            $job['unmatched'] = (int) $job['unmatched'] + 1;
            $job['lookups'] = (int) $job['lookups'] + 1;
            $job['items'][] = $item;
            return true;
        }
        if ($groupService !== '' && strcasecmp($groupService, 'TMDB') !== 0 && !$groupRiff && !$groupMst) {
            if (function_exists('app_log')) {
                app_log('scan', 'Folder scan service "' . $groupService . '" has no group lookup yet. file=' . $filename, [], 'warn');
            }
            $item['status'] = 'unmatched';
            $item['match_source'] = 'none';
            $job['unmatched'] = (int) $job['unmatched'] + 1;
            $job['lookups'] = (int) $job['lookups'] + 1;
            $job['items'][] = $item;
            return true;
        }
        if ($isMst) {
            $taken = scan_take_mst3k($job, $item, $itemNo, $filename, $key, $knownMatches);
            if ($taken !== null) {
                $job['items'][] = $taken;
                return true;
            }
            unset($item['lookup_source']);
        }
        if ($isRiff) {
            $taken = scan_take_rifftrax($job, $item, $itemNo, $filename, $key, $knownMatches);
            if ($taken !== null) {
                $job['items'][] = $taken;
                return true;
            }
            unset($item['lookup_source']);
        }
        $tmdbService = function_exists('lookup_service') ? lookup_service('TMDB') : null;
        if ($tmdbService instanceof TmdbVideoLookupService) {
            $payload = $tmdbService->firstResults($title, $year, $lookupFile, tmdb_search_meta_from_item($item));
        } else {
            $payload = tmdb_search_first_results($title, $year, $lookupFile, tmdb_search_meta_from_item($item));
        }
        $job['lookups'] = (int) $job['lookups'] + 1;
        $query = (string) ($payload['query'] ?? '');
        $tvSeries = $showFolder !== '' || ($payload['source'] ?? '') === 'tv';
        $weak = $query !== '' && (
            function_exists('search_query_skip_as_weak')
                ? search_query_skip_as_weak($query, $tvSeries)
                : (!$tvSeries && function_exists('search_query_is_weak') && search_query_is_weak($query))
        );
        $cands = [];
        foreach ($payload['results'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cid = (int) ($row['tmdb_id'] ?? 0);
            if ($cid < 1) {
                continue;
            }
            $cands[] = [
                'source' => 'TMDB',
                'id' => $cid,
                'title' => (string) ($row['title'] ?? ''),
                'year' => $row['year'] ?? null,
                'media_type' => (string) ($row['media_type'] ?? 'movie'),
            ];
            if (count($cands) >= (function_exists('tmdb_shortlist_limit') ? tmdb_shortlist_limit() : 6)) {
                break;
            }
        }
        $usable = ($weak || $cands === []) ? [] : $cands;
        $item['tmdb_candidates'] = $usable;

        if ($usable === []) {
            if (!$isRiff && !$isMst && !$fileForceTmdb && strcasecmp($groupService, 'TMDB') !== 0 && $showFolder === '' && function_exists('mst3k_identify')) {
                $mstHint = mst3k_identify($root, $path, $filename);
                if (!empty($mstHint['fallback'])) {
                    $item['lookup_source'] = 'MST3K';
                    if (($mstHint['title'] ?? '') !== '') {
                        $item['title'] = (string) $mstHint['title'];
                    }
                    $taken = scan_take_mst3k($job, $item, $itemNo, $filename, $key, $knownMatches);
                    if ($taken !== null) {
                        $job['items'][] = $taken;
                        return true;
                    }
                    unset($item['lookup_source']);
                }
            }
            if (!$isRiff && !$isMst && !$fileForceTmdb && strcasecmp($groupService, 'TMDB') !== 0 && $showFolder === '' && function_exists('rifftrax_identify')) {
                $hint = rifftrax_identify($root, $path, $filename);
                if (!empty($hint['fallback'])) {
                    $item['lookup_source'] = 'RiffTrax';
                    $taken = scan_take_rifftrax($job, $item, $itemNo, $filename, $key, $knownMatches);
                    if ($taken !== null) {
                        $job['items'][] = $taken;
                        return true;
                    }
                    unset($item['lookup_source']);
                }
            }
            $item['status'] = 'unmatched';
            $item['match_source'] = 'none';
            $job['unmatched'] = (int) $job['unmatched'] + 1;
            if ($showFolder !== '') {
                $item['show_folder'] = $showFolder;
                if (!isset($job['tv_shows']) || !is_array($job['tv_shows'])) {
                    $job['tv_shows'] = [];
                }
                $job['tv_shows'][$showFolder] = [
                    'tmdb_id' => 0,
                    'pending' => false,
                    'miss' => true,
                    'candidates' => [],
                ];
                if (function_exists('app_log')) {
                    app_log('tmdb', 'TMDB item ' . $itemNo . ' no show hits for ' . $showFolder . '; later episodes will not search again. file=' . $filename);
                }
            } else {
                $item['part_bundle'] = scan_part_bundle_key($item);
                scan_part_remember($job, $item, true);
                scan_queue_grok($job, $item, 'choose');
                if (function_exists('app_log')) {
                    app_log('tmdb', 'TMDB item ' . $itemNo . ' no usable hits; queued for Grok (' . scan_grok_pending($job) . ' waiting) file=' . $filename);
                }
            }
            $job['items'][] = $item;
            return true;
        }

        if (count($usable) === 1) {
            $tmdbId = (int) $usable[0]['id'];
            $mediaType = (string) ($usable[0]['media_type'] ?? '');
            if ($mediaType !== 'tv' && $mediaType !== 'movie') {
                $mediaType = (($item['kind'] ?? '') === 'show') ? 'tv' : 'movie';
            }
            $meta = function_exists('cache_read_title_for')
                ? cache_read_title_for($tmdbId, $mediaType)
                : cache_read_title($tmdbId);
            $cached = is_array($meta) ? $meta : (function_exists('cache_read_title') ? cache_read_title($tmdbId) : null);
            $expected = [
                'media_type' => $mediaType,
                'title' => (string) ($usable[0]['title'] ?? ''),
                'year' => $usable[0]['year'] ?? null,
            ];
            $cacheReason = 'hit';
            if (!is_array($meta)) {
                $cacheReason = (is_array($cached) && function_exists('cache_title_blocked') && cache_title_blocked($tmdbId, $mediaType))
                    ? 'other-type'
                    : 'miss';
            } elseif (function_exists('cache_title_conflicts') && cache_title_conflicts($meta, $expected)) {
                $cacheReason = 'disagrees';
                $meta = null;
            }
            if (function_exists('app_log')) {
                $cacheMedia = is_array($cached) ? (cache_title_kind($cached) !== '' ? cache_title_kind($cached) : 'none') : 'absent';
                $cacheYear = is_array($cached) && isset($cached['year']) && is_numeric($cached['year']) ? (string) (int) $cached['year'] : '-';
                $hitYear = isset($expected['year']) && is_numeric($expected['year']) ? (string) (int) $expected['year'] : '-';
                app_log(
                    'tmdb',
                    'TMDB item ' . $itemNo . ' cache ' . $tmdbId
                    . ' media=' . $cacheMedia
                    . ' title="' . (string) (is_array($cached) ? ($cached['title'] ?? '') : '') . '"'
                    . ' year=' . $cacheYear
                    . '; hit ' . $mediaType
                    . ' "' . (string) $expected['title'] . '" ' . $hitYear
                    . '; ' . $cacheReason . '.'
                );
            }
            if ($meta === null) {
                $fetched = tmdb_fetch_details($tmdbId, $mediaType);
                if (is_array($fetched) && (string) ($fetched['media_type'] ?? '') === $mediaType) {
                    $meta = $fetched;
                    if (function_exists('cache_write_title_for')) {
                        cache_write_title_for($tmdbId, $meta, $mediaType);
                    } else {
                        cache_write_title($tmdbId, $meta);
                    }
                }
                usleep(TMDB_REQUEST_SLEEP_US);
            }
            if ($meta !== null && !empty($meta['tmdb_id'])) {
                $item['tmdb_id'] = (int) $meta['tmdb_id'];
                $item['status'] = 'matched';
                $item['poster_path'] = $meta['poster_path'] ?? null;
                $item = library_set_auto_title($item, (string) ($meta['title'] ?? $title));
                if (!empty($meta['year'])) {
                    $item['year'] = (int) $meta['year'];
                }
                $item['genres'] = cache_string_list($meta['genres'] ?? []);
                if (function_exists('library_reset_primary_genre')) {
                    $item = library_reset_primary_genre($item);
                } elseif (function_exists('library_forget_primary_genre')) {
                    $item = library_forget_primary_genre($item);
                }
                $item['overview'] = trim((string) ($meta['overview'] ?? ''));
                $previousId = is_array($prev ?? null) ? (int) ($prev['tmdb_id'] ?? 0) : 0;
                if (function_exists('tmdb_has_rating') && tmdb_has_rating($meta)) {
                    $item = tmdb_copy_rating($item, $meta);
                } elseif ($previousId !== (int) ($meta['tmdb_id'] ?? 0)) {
                    unset($item['vote_average'], $item['vote_count']);
                }
                if (function_exists('tmdb_copy_runtime')) {
                    $item = tmdb_copy_runtime($item, $meta);
                }
                if ($previousId !== (int) ($meta['tmdb_id'] ?? 0)
                    && (!function_exists('tmdb_minutes_value') || tmdb_minutes_value($meta['runtime'] ?? null) === null)) {
                    unset($item['runtime']);
                }
                if (!empty($meta['media_type']) && is_string($meta['media_type'])) {
                    $item['media_type'] = $meta['media_type'];
                }
                if (function_exists('app_log')) {
                    $storedYear = isset($item['year']) && is_numeric($item['year']) ? (string) (int) $item['year'] : '-';
                    app_log(
                        'tmdb',
                        'TMDB item ' . $itemNo . ' stored ' . (int) $meta['tmdb_id']
                        . ' "' . (string) ($meta['title'] ?? '') . '"'
                        . ' year=' . $storedYear
                        . ' media=' . (string) ($item['media_type'] ?? '')
                        . ' poster=' . (string) ($meta['poster_path'] ?? '')
                    );
                }
                $item['match_source'] = 'tmdb';
                unset(
                    $item['lookup_source'],
                    $item['lookup_id'],
                    $item['detail_url'],
                    $item['original_year'],
                    $item['lookup_candidates']
                );
                if (function_exists('tmdb_enrich_item_episode')) {
                    $item = tmdb_enrich_item_episode($item, (int) $meta['tmdb_id']);
                }
                if ($showFolder !== '' && (($usable[0]['media_type'] ?? '') === 'tv' || ($item['kind'] ?? '') === 'show')) {
                    if (!isset($job['tv_shows']) || !is_array($job['tv_shows'])) {
                        $job['tv_shows'] = [];
                    }
                    $job['tv_shows'][$showFolder] = [
                        'tmdb_id' => (int) $meta['tmdb_id'],
                        'title' => (string) ($meta['title'] ?? $title),
                        'year' => $meta['year'] ?? null,
                        'poster_path' => $meta['poster_path'] ?? null,
                        'genres' => cache_string_list($meta['genres'] ?? []),
                    ];
                }
                $knownMatches[$key] = $item;
                $knownMatches[scan_match_key($item['display_title'], $item['year'])] = $item;
                scan_part_remember($job, $item);
                $job['found'] = (int) $job['found'] + 1;
                if (defined('GROK_VERIFY_SINGLES') && GROK_VERIFY_SINGLES) {
                    scan_queue_grok($job, $item, 'verify');
                }
                $job['items'][] = $item;
                return true;
            }
            $item['status'] = 'unmatched';
            $item['match_source'] = 'none';
            $job['unmatched'] = (int) $job['unmatched'] + 1;
            $item['part_bundle'] = scan_part_bundle_key($item);
            scan_part_remember($job, $item, true);
            scan_queue_grok($job, $item, 'choose');
            $job['items'][] = $item;
            return true;
        }

        $item['status'] = 'unmatched';
        $item['match_source'] = 'none';
        $item['tmdb_candidates'] = $usable;
        $job['unmatched'] = (int) $job['unmatched'] + 1;
        if ($showFolder !== '') {
            $item['show_folder'] = $showFolder;
            if (!isset($job['tv_shows']) || !is_array($job['tv_shows'])) {
                $job['tv_shows'] = [];
            }
            $job['tv_shows'][$showFolder] = [
                'tmdb_id' => 0,
                'pending' => true,
                'candidates' => $usable,
            ];
            if (function_exists('app_log')) {
                app_log('tmdb', 'TMDB item ' . $itemNo . ' ambiguous show; one Grok choice for ' . $showFolder . ' file=' . $filename);
            }
        } elseif (function_exists('app_log')) {
            app_log('tmdb', 'TMDB item ' . $itemNo . ' queued for Grok file=' . $filename);
        }
        if ($showFolder === '') {
            $item['part_bundle'] = scan_part_bundle_key($item);
            scan_part_remember($job, $item, true);
        }
        scan_queue_grok($job, $item, 'choose');
        $job['items'][] = $item;
        return true;
    } finally {
        if (function_exists('tmdb_scan_item_end')) {
            tmdb_scan_item_end();
        }
    }
}

function scan_job_finalize(array $job, bool $cancelled): array
{
    $files = is_array($job['files'] ?? null) ? $job['files'] : [];
    $old = cache_read_library();
    [$oldByPath, $known] = scan_index_library($old);
    foreach ($job['items'] as $item) {
        if (!is_array($item) || ($item['status'] ?? '') !== 'matched' || empty($item['title'])) {
            continue;
        }
        $jobLookup = (string) ($item['lookup_source'] ?? '');
        $siteJob = ($jobLookup === 'RiffTrax' || $jobLookup === 'MST3K')
            && (string) ($item['lookup_id'] ?? '') !== '';
        if (empty($item['tmdb_id']) && !$siteJob) {
            continue;
        }
        $known[scan_match_key((string) $item['title'], $item['year'] ?? null)] = $item;
        if (!empty($item['display_title'])) {
            $known[scan_match_key((string) $item['display_title'], $item['year'] ?? null)] = $item;
        }
    }

    $index = (int) ($job['index'] ?? 0);
    $total = count($files);
    while ($index < $total) {
        $file = $files[$index];
        if (is_array($file)) {
            scan_job_process_file($job, $file, $oldByPath, $known, true);
        }
        $index++;
        $job['index'] = $index;
    }

    $beforeItems = is_array($old['items'] ?? null) ? $old['items'] : [];
    $items = scan_job_catalog_items($job);
    $dropped = scan_count_dropped_items($beforeItems, $items);
    $library = [
        'version' => 1,
        'scanned_at' => time(),
        'video_roots' => $job['roots'] ?? settings_video_roots(),
        'items' => $items,
    ];
    if (!cache_write_library($library)) {
        throw new RuntimeException('Could not write the video catalog database. Check cache/ permissions.');
    }
    $orphans = function_exists('cache_prune_orphan_titles') ? cache_prune_orphan_titles($items) : 0;
    if ($dropped > 0 && function_exists('app_log')) {
        app_log('scan', 'Removed ' . $dropped . ' missing file' . ($dropped === 1 ? '' : 's') . ' from the catalog.', [
            'dropped' => $dropped,
            'title_cache' => $orphans,
        ]);
    }

    $found = (int) ($job['found'] ?? 0);
    $pending = (int) ($job['pending'] ?? 0);
    scan_job_clear();
    scan_clear_cancel();
    scan_status_write(array_merge([
        'state' => $cancelled ? 'stopped' : 'done',
        'phase' => $cancelled ? 'stopped' : 'done',
        'cancel_requested' => false,
        'started_at' => $job['started_at'] ?? null,
        'total' => $total,
        'pending' => $pending,
        'processed' => count($job['items']),
        'lookups' => (int) ($job['lookups'] ?? 0),
        'found' => $found,
        'matched' => $found,
        'unmatched' => (int) ($job['unmatched'] ?? 0),
        'unidentified' => (int) ($job['unidentified'] ?? 0),
        'mode' => scan_normalize_mode((string) ($job['mode'] ?? 'retry')),
        'paused' => false,
        'grok_matched' => (int) ($job['grok_matched'] ?? 0),
        'grok_attempted' => (int) ($job['grok_attempted'] ?? 0),
        'grok_cleared' => (int) ($job['grok_cleared'] ?? 0),
        'grok_queued' => is_array($job['grok_queue'] ?? null) ? count($job['grok_queue']) : 0,
        'grok_left' => 0,
        'catalog' => scan_job_catalog($job),
        'lookup_targets' => scan_lookup_targets_from($job),
        'message' => ($cancelled ? scan_catalog_title(scan_job_catalog($job)) . ' scan stopped. ' : scan_catalog_title(scan_job_catalog($job)) . ' scan finished. ')
            . 'TMDB found ' . $found . '. ' . scan_grok_match_phrase($job) . '.',
    ], scan_grok_cost_fields($job)));
    if (function_exists('catalog_store_record_scan')) {
        catalog_store_record_scan('video', $job, $cancelled);
    }
    $batches = (int) ($job['grok_batches'] ?? 0);
    if ($batches > 0 && function_exists('app_log')) {
        $usd = (float) ($job['grok_cost_usd'] ?? 0);
        $label = function_exists('grok_format_usd') ? grok_format_usd($usd) : ('$' . number_format($usd, 4, '.', ''));
        app_log('grok', 'Grok done batches=' . $batches
            . ' prompt=' . (int) ($job['grok_prompt_tokens'] ?? 0)
            . ' completion=' . (int) ($job['grok_completion_tokens'] ?? 0)
            . ' cached=' . (int) ($job['grok_cached_tokens'] ?? 0)
            . ' est=' . $label);
    }
    if (function_exists('app_log')) {
        app_log('scan', ($cancelled ? scan_catalog_title(scan_job_catalog($job)) . ' scan stopped. ' : scan_catalog_title(scan_job_catalog($job)) . ' scan finished. ')
            . 'Found ' . $found . ' of ' . $pending . ', lookups ' . (int) ($job['lookups'] ?? 0) . '.', [
            'found' => $found,
            'pending' => $pending,
            'lookups' => (int) ($job['lookups'] ?? 0),
            'cancelled' => $cancelled,
        ], $cancelled ? 'warn' : 'info');
    }
    return scan_status_read();
}

function scan_job_continue(bool $resumePause = false): array
{
    $job = scan_job_read();
    if (($job['state'] ?? '') !== 'running') {
        return scan_status_read();
    }

    if (scan_cancelled()) {
        $job['cancel'] = true;
        $job['phase'] = 'stopping';
        $job['message'] = 'Stop requested. Saving ' . scan_catalog_label(scan_job_catalog($job)) . ' catalog…';
        scan_job_publish($job);
        scan_job_write_library($job);
        return scan_job_finalize($job, true);
    }

    $pauseOn = function_exists('grok_dev_pause_each_batch') && grok_dev_pause_each_batch();
    if (!empty($job['wait_continue'])) {
        if ($pauseOn && !$resumePause) {
            $job['phase'] = 'lookup';
            scan_job_write($job);
            scan_job_publish($job, ['paused' => true]);
            $status = scan_status_read();
            $status['paused'] = true;
            return $status;
        }
        $job['wait_continue'] = false;
        $job['phase'] = 'lookup';
        $job['message'] = 'Continuing ' . scan_catalog_label(scan_job_catalog($job)) . ' scan…';
        scan_job_write($job);
    }

    $files = is_array($job['files'] ?? null) ? $job['files'] : [];
    $total = count($files);
    $index = (int) ($job['index'] ?? 0);
    $filesDone = $index >= $total;

    if (scan_grok_batch_ready($job, $filesDone)) {
        return scan_job_run_grok_batch($job, $filesDone);
    }
    if ($filesDone) {
        return scan_job_finalize($job, false);
    }

    $old = cache_read_library();
    [$oldByPath, $known] = scan_index_library($old);
    foreach ($job['items'] as $item) {
        if (is_array($item) && ($item['status'] ?? '') === 'matched' && !empty($item['tmdb_id']) && !empty($item['title'])) {
            $known[scan_match_key((string) $item['title'], $item['year'] ?? null)] = $item;
            if (!empty($item['display_title'])) {
                $known[scan_match_key((string) $item['display_title'], $item['year'] ?? null)] = $item;
            }
        }
    }

    $lookupDeadline = hrtime(true) + 1800000000;
    $drainDeadline = hrtime(true) + 8000000000;
    $lookupsThisTick = 0;
    $progress = 0;
    $pending = (int) ($job['pending'] ?? 0);
    $lookupsDone = (int) ($job['lookups'] ?? 0);
    $draining = $pending > 0 && $lookupsDone >= $pending;

    while ($index < $total) {
        if ($progress > 0 && scan_cancelled()) {
            $job['index'] = $index;
            $job['cancel'] = true;
            scan_job_write($job);
            scan_job_write_library($job);
            return scan_job_finalize($job, true);
        }
        if ($lookupsThisTick >= 3) {
            break;
        }
        if ($lookupsThisTick > 0 && hrtime(true) >= $lookupDeadline) {
            break;
        }
        if ($lookupsThisTick === 0 && $progress > 0 && hrtime(true) >= $drainDeadline) {
            break;
        }
        $file = $files[$index];
        $didLookup = false;
        if (is_array($file)) {
            $didLookup = scan_job_process_file($job, $file, $oldByPath, $known, false);
        }
        $index++;
        $job['index'] = $index;
        $progress++;
        if ($didLookup) {
            $lookupsThisTick++;
            $draining = false;
            $waiting = scan_grok_pending($job);
            $job['message'] = scan_lookup_message((int) $job['found'], (int) $job['pending'], scan_job_catalog($job));
            if ($waiting > 0) {
                $job['message'] .= ' Grok queue ' . $waiting . '/' . scan_grok_batch_size() . '.';
            }
            scan_job_publish($job);
            if (scan_grok_batch_ready($job, $index >= $total)) {
                scan_job_write($job);
                return scan_job_run_grok_batch($job, $index >= $total);
            }
        } elseif ($draining && $progress === 1) {
            $job['message'] = 'Updating ' . scan_catalog_label(scan_job_catalog($job)) . ' catalog… ' . $index . ' / ' . $total . ' files.';
            scan_job_publish($job);
        }
    }

    if ($index >= $total) {
        if (scan_grok_batch_ready($job, true)) {
            scan_job_write($job);
            return scan_job_run_grok_batch($job, true);
        }
        return scan_job_finalize($job, false);
    }

    if ($draining) {
        $job['message'] = 'Updating ' . scan_catalog_label(scan_job_catalog($job)) . ' catalog… ' . $index . ' / ' . $total . ' files.';
    } else {
        $waiting = scan_grok_pending($job);
        $job['message'] = scan_lookup_message((int) $job['found'], (int) $job['pending'], scan_job_catalog($job));
        if ($waiting > 0) {
            $job['message'] .= ' Grok queue ' . $waiting . '/' . scan_grok_batch_size() . '.';
        }
    }
    scan_job_write($job);
    scan_job_publish($job, ['paused' => false]);
    return scan_status_read();
}

function scan_job_run_grok_batch(array $job, bool $filesDone): array
{
    if (scan_cancelled()) {
        scan_job_write_library($job);
        return scan_job_finalize($job, true);
    }
    if (!scan_grok_on()) {
        if ($filesDone) {
            return scan_job_finalize($job, false);
        }
        $job['phase'] = 'lookup';
        $job['wait_continue'] = false;
        scan_job_write($job);
        scan_job_publish($job, ['paused' => false]);
        return scan_status_read();
    }
    $pending = scan_grok_pending($job);
    if ($pending < 1) {
        if ($filesDone) {
            return scan_job_finalize($job, false);
        }
        $job['phase'] = 'lookup';
        scan_job_write($job);
        scan_job_publish($job, ['paused' => false]);
        return scan_status_read();
    }

    $batch = min($pending, scan_grok_batch_size());
    $job['phase'] = 'grok';
    $job['wait_continue'] = false;
    $job['message'] = 'Grok: resolving ' . $batch . ' queued titles…';
    scan_job_write($job);
    scan_job_publish($job, ['paused' => false]);
    if (function_exists('app_log')) {
        app_log('grok', 'Grok batch starting (' . $batch . ' titles, ' . $pending . ' waiting).');
    }

    if (function_exists('grok_run_scan_batch')) {
        grok_run_scan_batch($job);
    }
    scan_job_write_library($job);

    $left = scan_grok_pending($job);
    $moreWork = !$filesDone || $left > 0;
    $pause = $moreWork
        && function_exists('grok_dev_pause_each_batch')
        && grok_dev_pause_each_batch();

    if (!$moreWork) {
        $job['phase'] = 'lookup';
        $job['wait_continue'] = false;
        $job['message'] = 'Grok finished. ' . scan_grok_match_phrase($job) . '.';
        scan_job_write($job);
        return scan_job_finalize($job, false);
    }

    $job['phase'] = 'lookup';
    if ($pause) {
        $job['wait_continue'] = true;
        $job['message'] = 'Grok batch done. ' . scan_grok_match_phrase($job)
            . ' (' . $left . ' Grok left). Press Continue.';
        scan_job_write($job);
        scan_job_publish($job, ['paused' => true]);
        if (function_exists('app_log')) {
            app_log('grok', (string) $job['message']);
        }
        $status = scan_status_read();
        $status['paused'] = true;
        return $status;
    }

    $job['wait_continue'] = false;
    $job['message'] = 'Grok batch done. Continuing ' . scan_catalog_label(scan_job_catalog($job)) . ' TMDB…';
    scan_job_write($job);
    scan_job_publish($job, ['paused' => false]);
    $status = scan_status_read();
    $status['paused'] = false;
    return $status;
}

function scan_job_continue_grok(array $job): array
{
    $files = is_array($job['files'] ?? null) ? $job['files'] : [];
    $filesDone = (int) ($job['index'] ?? 0) >= count($files);
    return scan_job_run_grok_batch($job, $filesDone);
}

function scan_grok_is_running(): bool
{
    if (!function_exists('grok_status_read')) {
        return false;
    }
    return (grok_status_read()['state'] ?? '') === 'running';
}

function scan_fail(Throwable $e): array
{
    scan_job_clear();
    $where = basename($e->getFile()) . ':' . $e->getLine();
    $message = $e->getMessage() . ' (' . $where . ')';
    if (function_exists('app_log')) {
        app_log('scan', $message, [], 'error');
    }
    scan_status_write([
        'state' => 'error',
        'cancel_requested' => false,
        'message' => $message,
    ]);
    return scan_status_read();
}

function scan_tick(bool $allowStart = false, string $mode = 'retry', bool $resumePause = false, string $catalog = 'video', string $groupKey = ''): array
{
    try {
        return scan_tick_run($allowStart, $mode, $resumePause, $catalog, $groupKey);
    } catch (Throwable $e) {
        return scan_fail($e);
    }
}

function scan_tick_run(bool $allowStart = false, string $mode = 'retry', bool $resumePause = false, string $catalog = 'video', string $groupKey = ''): array
{
    cache_init();
    $mode = scan_normalize_mode($mode);
    $catalog = scan_catalog_normalize($catalog);
    $job = scan_job_read();
    $statusNow = scan_status_read();
    $jobRunning = ($job['state'] ?? '') === 'running';
    $statusRunning = ($statusNow['state'] ?? '') === 'running';
    // A crash writes status error/done and used to leave scan-job.json on running.
    // That is not a live scan and it is not a pause. Drop it so Start / Re-scan can proceed.
    if ($jobRunning && !$statusRunning) {
        scan_job_clear();
        $job = ['state' => 'idle'];
        $jobRunning = false;
        if (function_exists('app_log')) {
            $prior = trim((string) ($statusNow['message'] ?? ''));
            if (strlen($prior) > 180) {
                $prior = substr($prior, 0, 177) . '...';
            }
            app_log(
                'scan',
                $prior !== ''
                    ? ('No scan was running. Cleared a leftover job from an earlier error: ' . $prior)
                    : 'No scan was running. Cleared a leftover job so this scan can start.',
                [],
                'warn'
            );
        }
    }
    if ($jobRunning) {
        if ($allowStart) {
            $status = $statusNow;
            $scope = trim((string) ($job['scope_label'] ?? ''));
            $status['busy'] = true;
            $status['already_running'] = true;
            $status['message'] = $scope !== ''
                ? ('A re-scan of ' . $scope . ' is already running.')
                : 'A scan is already running.';
            if (function_exists('app_log')) {
                app_log('scan', (string) $status['message'], [], 'warn');
            }
            return $status;
        }
        return scan_job_continue($resumePause);
    }
    if (!$allowStart) {
        $status = scan_status_read();
        if (($status['state'] ?? '') === 'running') {
            $title = scan_catalog_title((string) ($status['catalog'] ?? 'video'));
            $message = $title . ' scan interrupted. Start again from the scan page.';
            if (function_exists('app_log')) {
                app_log('scan', $message, [], 'error');
            }
            scan_status_write([
                'state' => 'error',
                'cancel_requested' => false,
                'message' => $message,
            ]);
            return scan_status_read();
        }
        return $status;
    }
    // Replace a previous error before the library is read, so the overlay poll
    // does not keep painting that message while this start is still working.
    scan_status_write([
        'state' => 'running',
        'phase' => 'walk',
        'cancel_requested' => false,
        'paused' => false,
        'catalog' => $catalog,
        'message' => 'Starting scan…',
    ]);
    return scan_job_begin($mode, $catalog, $groupKey);
}

function scan_build_library(?callable $progress = null): array
{
    $status = scan_tick(true);
    while (($status['state'] ?? '') === 'running') {
        if ($progress && !empty($status['message'])) {
            $progress((string) $status['message']);
        }
        $status = scan_job_continue(true);
    }
    $old = cache_read_library();
    return [
        'files' => (int) ($status['total'] ?? count($old['items'])),
        'lookups' => (int) ($status['lookups'] ?? 0),
        'unmatched' => (int) ($status['unmatched'] ?? 0),
        'reused' => 0,
        'matched' => (int) ($status['matched'] ?? 0),
        'cancelled' => ($status['state'] ?? '') === 'stopped',
        'phase' => (string) ($status['phase'] ?? ''),
        'library' => $old,
    ];
}

function library_sync_video_catalog(): array
{
    cache_init();
    $roots = settings_video_roots();
    $old = cache_read_library();
    $oldItems = is_array($old['items'] ?? null) ? $old['items'] : [];
    $oldCount = 0;
    $oldByKey = [];
    $knownMatches = [];

    foreach ($oldItems as $item) {
        if (!is_array($item)) {
            continue;
        }
        $oldCount++;
        $root = settings_item_root($item, $old);
        $path = (string) ($item['path'] ?? '');
        if ($root !== '' && $path !== '') {
            $oldByKey[$root . "\n" . $path] = $item;
        }
        $lookupKnown = (string) ($item['lookup_source'] ?? '');
        $siteKnown = ($item['status'] ?? '') === 'matched'
            && ($lookupKnown === 'RiffTrax' || $lookupKnown === 'MST3K')
            && (string) ($item['lookup_id'] ?? '') !== '';
        if (((($item['status'] ?? '') === 'matched' && !empty($item['tmdb_id'])) || $siteKnown) && !empty($item['title'])) {
            $knownMatches[scan_match_key((string) $item['title'], $item['year'] ?? null)] = $item;
            if (!empty($item['display_title'])) {
                $knownMatches[scan_match_key((string) $item['display_title'], $item['year'] ?? null)] = $item;
            }
        }
    }

    $items = [];
    $seen = [];
    $walkedRoots = [];
    foreach ($roots as $root) {
        if (settings_path_status($root) !== 'ok') {
            continue;
        }
        $walkedRoots[settings_normalize_path($root)] = true;
        foreach (scan_files($root) as $file) {
            $path = $file['path'];
            $fileRoot = (string) $file['root'];
            $key = $fileRoot . "\n" . $path;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $prev = $oldByKey[$key] ?? null;
            $unchanged = $prev
                && (int) ($prev['mtime'] ?? 0) === $file['mtime']
                && (int) ($prev['size'] ?? 0) === $file['size'];
            if ($unchanged || ($prev && library_is_manual($prev))) {
                $items[] = library_carry_file($prev, $file);
                continue;
            }

            $category = settings_category_for_root($fileRoot);
            $parsed = scan_parse_path($fileRoot, $path, $category);
            $title = $parsed['title'] !== '' ? $parsed['title'] : strip_extension($file['filename']);
            $year = $parsed['year'];
            $item = [
                'id' => cache_item_id($path, $fileRoot),
                'root' => $fileRoot,
                'path' => $path,
                'filename' => $file['filename'],
                'mtime' => $file['mtime'],
                'size' => $file['size'],
                'title' => $title,
                'year' => $year,
                'season' => $parsed['season'],
                'episode' => $parsed['episode'],
                'kind' => (string) ($parsed['kind'] ?? 'movie'),
                'grouped' => ((string) ($parsed['kind'] ?? '') === 'show') || !empty($parsed['grouped']),
                'episode_title' => (string) ($parsed['episode_title'] ?? ''),
                'part' => (string) ($parsed['part'] ?? ''),
                'category' => $category,
                'tmdb_id' => null,
                'status' => 'unidentified',
                'poster_path' => null,
                'display_title' => $title,
                'match_source' => 'none',
                'genres' => [],
            ];
            if (is_array($prev) && library_has_custom_episode_title($prev)) {
                $item['episode_title'] = (string) ($prev['episode_title'] ?? '');
                $item['episode_title_source'] = 'user';
            }

            $matchKey = scan_match_key($title, $year);
            $source = $knownMatches[$matchKey] ?? null;
            if ($source && !empty($source['tmdb_id'])) {
                $tmdbId = (int) $source['tmdb_id'];
                $meta = scan_cached_title($item, $source, $tmdbId);
                $item['tmdb_id'] = $tmdbId;
                $item['status'] = 'matched';
                $item['poster_path'] = (is_array($meta) ? ($meta['poster_path'] ?? null) : null) ?? ($source['poster_path'] ?? null);
                $item = library_set_auto_title($item, (string) ((is_array($meta) ? ($meta['title'] ?? null) : null) ?? $source['display_title'] ?? $title));
                if (is_array($meta) && !empty($meta['year'])) {
                    $item['year'] = (int) $meta['year'];
                } elseif (!empty($source['year'])) {
                    $item['year'] = (int) $source['year'];
                }
                $item['genres'] = cache_string_list((is_array($meta) ? ($meta['genres'] ?? null) : null) ?: ($source['genres'] ?? []));
                if (function_exists('library_reset_primary_genre')) {
                    $item = library_reset_primary_genre($item);
                } elseif (function_exists('library_forget_primary_genre')) {
                    $item = library_forget_primary_genre($item);
                }
                if (is_array($meta)) {
                    $fromMeta = trim((string) ($meta['overview'] ?? ''));
                    if ($fromMeta !== '') {
                        $item['overview'] = $fromMeta;
                    }
                    if (function_exists('tmdb_copy_rating')) {
                        $item = tmdb_copy_rating($item, $meta);
                    }
                    if (function_exists('tmdb_copy_runtime')) {
                        $item = tmdb_copy_runtime($item, $meta);
                    }
                    if (!empty($meta['media_type']) && is_string($meta['media_type'])) {
                        $item['media_type'] = $meta['media_type'];
                    }
                }
                $item['match_source'] = 'direct';
            } elseif ($source && (string) ($source['lookup_id'] ?? '') !== '' && function_exists('lookup_copy_site_item')) {
                $sourceLookup = (string) ($source['lookup_source'] ?? '');
                $parsedLookup = (string) ($parsed['lookup_source'] ?? '');
                $copyRiff = $sourceLookup === 'RiffTrax' && $parsedLookup !== 'MST3K';
                $copyMst = $sourceLookup === 'MST3K' && $parsedLookup === 'MST3K';
                if ($copyRiff || $copyMst) {
                    $item = lookup_copy_site_item($item, $source);
                }
            }

            $items[] = $item;
        }
    }

    $configured = [];
    foreach ($roots as $root) {
        $configured[settings_normalize_path($root)] = true;
    }
    foreach ($oldItems as $item) {
        if (!is_array($item)) {
            continue;
        }
        if (function_exists('library_item_physical') && library_item_physical($item)) {
            $key = scan_item_key($item);
            if ($key === '' || $key === "\n") {
                $key = 'physical:' . (string) ($item['id'] ?? '');
            }
            if (!isset($seen[$key])) {
                $items[] = $item;
                $seen[$key] = true;
            }
            continue;
        }
        if ((string) ($item['path'] ?? '') === '') {
            continue;
        }
        $root = settings_item_root($item, $old);
        $path = (string) ($item['path'] ?? '');
        $key = $root . "\n" . $path;
        if (isset($seen[$key])) {
            continue;
        }
        if ($root !== '' && isset($walkedRoots[$root])) {
            continue;
        }
        if ($root !== '' && isset($configured[$root])) {
            $items[] = $item;
            $seen[$key] = true;
        }
    }

    $library = [
        'version' => 1,
        'scanned_at' => $items === [] ? null : (int) ($old['scanned_at'] ?? time()),
        'video_roots' => $roots,
        'items' => $items,
    ];
    if ($items !== [] && empty($library['scanned_at'])) {
        $library['scanned_at'] = time();
    }

    if (!cache_write_library($library)) {
        throw new RuntimeException('Could not update the video catalog. Check cache/ permissions.');
    }
    if (function_exists('cache_prune_orphan_titles')) {
        cache_prune_orphan_titles($items);
    }

    $newCount = count($items);
    $added = 0;
    $removed = 0;
    foreach ($seen as $key => $unused) {
        if (!isset($oldByKey[$key])) {
            $added++;
        }
    }
    foreach ($oldByKey as $key => $unused) {
        if (!isset($seen[$key])) {
            $removed++;
        }
    }

    return [
        'before' => $oldCount,
        'after' => $newCount,
        'added' => $added,
        'removed' => $removed,
    ];
}
