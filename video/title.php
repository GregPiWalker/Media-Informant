<?php
declare(strict_types=1);

require dirname(__DIR__) . '/lib/config.php';
require_once dirname(__DIR__) . '/lib/cache.php';
require_once dirname(__DIR__) . '/lib/settings.php';
require dirname(__DIR__) . '/lib/folders.php';
require_once dirname(__DIR__) . '/lib/tmdb.php';

cache_init();

$id = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
if ($id === '' && isset($_POST['id']) && is_string($_POST['id'])) {
    $id = $_POST['id'];
}
if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
    $id = '';
}
$gkey = isset($_GET['gkey']) && is_string($_GET['gkey']) ? $_GET['gkey'] : '';
if ($gkey === '' && isset($_POST['gkey']) && is_string($_POST['gkey'])) {
    $gkey = $_POST['gkey'];
}
if (strlen($gkey) > 400) {
    $gkey = '';
}

function title_self_url(string $id, string $gkey, array $extra = []): string
{
    $q = array_merge(['id' => $id], $extra);
    if ($gkey !== '') {
        $q['gkey'] = $gkey;
    }
    return 'title.php?' . http_build_query($q);
}
$library = cache_read_library();
$item = $id !== '' ? cache_find_item($library, $id) : null;
if ($item !== null && !settings_item_in_roots($item, settings_video_roots(), $library)) {
    $item = null;
}

$error = '';
$editing = isset($_GET['edit']);
$editDraft = null;
$sourceBlocked = false;
if ($item !== null) {
    $pendingCommand = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $pendingCommand = (string) ($_POST['action'] ?? '');
        if ($pendingCommand === '' && $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $pendingCommand = 'save_data';
        }
    } elseif ($editing) {
        $pendingCommand = 'edit';
    }
    if ($pendingCommand !== '') {
        $sourceNotice = source_command_block($item, $pendingCommand);
        if ($sourceNotice !== null) {
            $error = $sourceNotice;
            $editing = false;
            $sourceBlocked = true;
        }
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $error = 'That image is too large to upload.';
    $editing = true;
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ((string) ($_POST['action'] ?? '') === 'treat_individual' || (string) ($_POST['action'] ?? '') === 'treat_series')) {
    $grouped = (string) ($_POST['action'] ?? '') === 'treat_series';
    $updated = cache_update_item($id, static function (array $row) use ($grouped): array {
        return library_set_item_grouped($row, $grouped);
    });
    if ($updated === null) {
        $error = 'Could not update how this file is treated. Check that cache/ is writable.';
    } else {
        $item = $updated;
        if (function_exists('app_log')) {
            app_log('title', ($grouped ? 'Treat as series: ' : 'Treat individually: ')
                . (string) ($item['display_title'] ?? $item['title'] ?? $id) . '.', ['id' => $id, 'grouped' => $grouped]);
        }
        header('Location: ' . title_self_url($id, $gkey), true, 303);
        exit;
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ((string) ($_POST['action'] ?? '') === 'folder_as_show' || (string) ($_POST['action'] ?? '') === 'folder_as_movie')) {
    $home = folder_home_for_file((string) ($item['path'] ?? ''));
    $root = (string) ($item['root'] ?? '');
    $kind = (string) ($_POST['action'] ?? '') === 'folder_as_movie' ? 'movie' : 'show';
    if ($home === '' || $root === '') {
        $error = 'This file is not inside a show folder.';
    } elseif (!folder_set_user_kind($root, $home, $kind)) {
        $error = 'Could not save the folder type. Check that cache/ is writable.';
    } else {
        $n = library_reclassify_folder($root, $home);
        if (function_exists('app_log')) {
            app_log('title', 'Set folder “' . $home . '” as ' . $kind . ' (' . $n . ' files).', [
                'id' => $id,
                'kind' => $kind,
            ]);
        }
        header('Location: index.php', true, 303);
        exit;
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'exclude_parent') {
    $parent = settings_item_parent_dir($item);
    $fail = settings_add_video_exclude($parent);
    if ($fail !== null) {
        $error = $fail;
    } else {
        require_once dirname(__DIR__) . '/lib/scanner.php';
        $dropped = cache_prune_excluded_items();
        if (function_exists('scan_job_strip_excluded')) {
            scan_job_strip_excluded();
        }
        if (function_exists('app_log')) {
            app_log('config', 'Excluded parent folder ' . $parent . '.', [
                'id' => $id,
                'dropped' => $dropped,
            ]);
        }
        header('Location: index.php', true, 303);
        exit;
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'hide') {
    $updated = cache_update_item($id, static function (array $row): array {
        return library_set_hidden($row, true);
    });
    if ($updated === null) {
        $error = 'Could not hide this file. Check that cache/ is writable.';
    } else {
        $item = $updated;
        if (function_exists('app_log')) {
            app_log('title', 'Hid “' . (string) ($item['display_title'] ?? $item['title'] ?? $id) . '”.', ['id' => $id]);
        }
        if (!settings_show_hidden()) {
            header('Location: index.php', true, 303);
            exit;
        }
        header('Location: ' . title_self_url($id, $gkey), true, 303);
        exit;
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'remove') {
    if ((string) ($_POST['confirm'] ?? '') !== 'yes') {
        $error = 'Say Yes to remove this disc.';
    } elseif (!library_item_physical($item)) {
        $error = 'Only a physical disc can be removed from the catalog this way.';
    } else {
        require_once dirname(__DIR__) . '/lib/scanner.php';
        $lock = function_exists('scan_lock_open') ? scan_lock_open() : false;
        if (function_exists('scan_lock_try') && !scan_lock_try($lock)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            $error = 'A scan is running. Wait until it finishes.';
        } else {
            $removed = false;
            try {
                $removed = function_exists('catalog_store_drop_file')
                    ? catalog_store_drop_file('video', (string) ($item['root'] ?? ''), (string) ($item['path'] ?? ''))
                    : null;
                if ($removed === true) {
                    $posterPath = isset($item['poster_path']) && is_string($item['poster_path']) ? $item['poster_path'] : null;
                    $disk = function_exists('poster_local_disk') ? poster_local_disk($posterPath) : null;
                    if (is_string($disk) && $disk !== '' && is_file($disk)) {
                        @unlink($disk);
                    }
                }
            } finally {
                if (function_exists('scan_lock_release')) {
                    scan_lock_release($lock);
                } elseif (is_resource($lock)) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
            $label = (string) ($item['display_title'] ?? $item['title'] ?? 'Untitled');
            if ($removed === true) {
                if (function_exists('app_log')) {
                    app_log('title', 'Removed physical disc “' . $label . '”.', ['id' => $id]);
                }
                header('Location: index.php', true, 303);
                exit;
            }
            if ($removed === null) {
                $error = 'Could not remove the disc. Check that cache/ is writable.';
                if (function_exists('app_log')) {
                    app_log('title', 'Could not remove physical disc “' . $label . '”.', ['id' => $id], 'warn');
                }
            } else {
                $error = 'That disc is not in the catalog.';
            }
        }
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'unhide') {
    $updated = cache_update_item($id, static function (array $row): array {
        return library_set_hidden($row, false);
    });
    if ($updated === null) {
        $error = 'Could not unhide this file. Check that cache/ is writable.';
    } else {
        $item = $updated;
        if (function_exists('app_log')) {
            app_log('title', 'Unhid “' . (string) ($item['display_title'] ?? $item['title'] ?? $id) . '”.', ['id' => $id]);
        }
        header('Location: ' . title_self_url($id, $gkey), true, 303);
        exit;
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'clear_match') {
    $updated = cache_update_item($id, static function (array $row): array {
        return library_clear_match($row);
    });
    if ($updated === null) {
        $error = 'Could not clear the match. Check that cache/ is writable.';
    } else {
        $item = $updated;
        if (function_exists('app_log')) {
            app_log('match', 'Cleared match; set unidentified: ' . (string) ($item['display_title'] ?? $item['title'] ?? $id) . '.', ['id' => $id]);
        }
        header('Location: ' . title_self_url($id, $gkey), true, 303);
        exit;
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'set_primary') {
    $storedGenres = cache_string_list($item['genres'] ?? []);
    $primaryGenre = library_posted_primary_genre((string) ($_POST['primary_genre'] ?? ''), $storedGenres);
    if ($primaryGenre === '') {
        $error = 'That genre is not on this file.';
    } elseif (strcasecmp(library_primary_genre($item), $primaryGenre) === 0) {
        header('Location: ' . title_self_url($id, $gkey), true, 303);
        exit;
    } else {
        $updated = cache_update_item($id, static function (array $row) use ($primaryGenre): array {
            $row['primary_genre'] = $primaryGenre;
            return $row;
        });
        if ($updated === null) {
            $error = 'Could not save the primary genre. Check that cache/ is writable.';
        } else {
            $item = $updated;
            if (function_exists('app_log')) {
                app_log('title', 'Set primary genre for “' . (string) ($item['display_title'] ?? $item['title'] ?? $id) . '”.', ['id' => $id, 'primary' => 'yes']);
            }
            header('Location: ' . title_self_url($id, $gkey), true, 303);
            exit;
        }
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'clear_watched') {
    $cleared = function_exists('catalog_clear_watched') && catalog_clear_watched('video', $id);
    if (!$cleared) {
        $error = 'Could not clear last watched. Check that cache/ is writable.';
    } else {
        $label = trim((string) ($item['display_title'] ?? $item['title'] ?? ''));
        if ($label === '') {
            $label = 'Untitled';
        }
        if (function_exists('app_log')) {
            app_log('title', 'Cleared last watched for “' . $label . '”.', ['id' => $id]);
        }
        header('Location: ' . title_self_url($id, $gkey), true, 303);
        exit;
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'set_rating') {
    $rawRating = $_POST['personal_rating'] ?? '';
    $rating = null;
    $ratingOk = false;
    if ($rawRating === '' || $rawRating === '0' || $rawRating === 0) {
        $rating = null;
        $ratingOk = true;
    } elseif (is_numeric($rawRating)) {
        $ratingNumber = (int) $rawRating;
        if ($ratingNumber >= 1 && $ratingNumber <= 5) {
            $rating = $ratingNumber;
            $ratingOk = true;
        }
    }
    if (!$ratingOk) {
        $error = 'Choose a rating from 1 to 5.';
    } else {
        $label = trim((string) ($item['display_title'] ?? $item['title'] ?? ''));
        if ($label === '') {
            $label = 'Untitled';
        }
        if (!function_exists('catalog_save_rating') || !catalog_save_rating('video', $id, $rating, $label)) {
            $error = 'Could not save your rating. Check that cache/ is writable.';
        } else {
            header('Location: ' . title_self_url($id, $gkey), true, 303);
            exit;
        }
    }
}

if (!$sourceBlocked && $item !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string) ($_POST['action'] ?? '') === 'save_data') {
    $displayTitle = trim((string) ($_POST['display_title'] ?? ''));
    if (strlen($displayTitle) > 200) {
        $displayTitle = substr($displayTitle, 0, 200);
    }
    if ($displayTitle === '') {
        $displayTitle = trim((string) ($item['display_title'] ?? $item['title'] ?? 'Untitled'));
        if ($displayTitle === '') {
            $displayTitle = 'Untitled';
        }
    }
    $overview = trim((string) ($_POST['overview'] ?? ''));
    if (strlen($overview) > 8000) {
        $overview = substr($overview, 0, 8000);
    }
    $genres = library_posted_genres($_POST['genres'] ?? []);
    $primaryGenre = library_posted_primary_genre(isset($_POST['primary_genre']) ? (string) $_POST['primary_genre'] : '', $genres);
    $saveEpisodeTitle = library_item_kind($item) === 'show' && array_key_exists('episode_title', $_POST);
    $postedEpisodeTitle = '';
    if ($saveEpisodeTitle) {
        $postedEpisodeTitle = trim((string) $_POST['episode_title']);
        if (strlen($postedEpisodeTitle) > 200) {
            $postedEpisodeTitle = substr($postedEpisodeTitle, 0, 200);
        }
    }
    $yearParsed = library_posted_year($_POST['year'] ?? '');
    $posterParsed = $yearParsed['error'] === ''
        ? library_take_poster_upload($id, isset($_POST['remove_poster']))
        : ['ok' => true, 'error' => '', 'apply' => false, 'poster_path' => null];
    $postedYear = $yearParsed['year'];
    $applyPoster = (bool) $posterParsed['apply'];
    $posterPath = $posterParsed['poster_path'];
    $storedNotes = function_exists('catalog_notes_normalize')
        ? catalog_notes_normalize((string) ($_POST['notes'] ?? ''))
        : null;
    $editDraft = [
        'title' => $displayTitle,
        'overview' => $overview,
        'genres' => $genres,
        'primary_genre' => $primaryGenre,
        'year' => $yearParsed['error'] === '' ? $postedYear : trim((string) ($_POST['year'] ?? '')),
        'notes' => $storedNotes ?? '',
    ];
    if ($saveEpisodeTitle) {
        $editDraft['episode_title'] = $postedEpisodeTitle;
    }
    if ($yearParsed['error'] !== '') {
        $error = $yearParsed['error'];
        $editing = true;
    } elseif ($posterParsed['error'] !== '') {
        $error = $posterParsed['error'];
        $editing = true;
    } else {
    $updated = cache_update_item($id, static function (array $row) use ($displayTitle, $overview, $genres, $primaryGenre, $postedYear, $applyPoster, $posterPath, $saveEpisodeTitle, $postedEpisodeTitle): array {
        $row['display_title'] = $displayTitle;
        $row['title_source'] = 'user';
        $row['overview'] = $overview;
        $row['genres'] = $genres;
        if ($primaryGenre === '') {
            unset($row['primary_genre']);
        } else {
            $row['primary_genre'] = $primaryGenre;
        }
        if ($saveEpisodeTitle) {
            if ($postedEpisodeTitle === '') {
                $row['episode_title'] = '';
                unset($row['episode_title_source']);
            } else {
                $row['episode_title'] = $postedEpisodeTitle;
                $row['episode_title_source'] = 'user';
            }
        }
        return library_apply_edit_media($row, $postedYear, $applyPoster, is_string($posterPath) ? $posterPath : null);
    });
    if ($updated === null) {
        $error = 'Could not save. Check that cache/ is writable.';
        $editing = true;
        $item['display_title'] = $displayTitle;
        $item['title_source'] = 'user';
        $item['overview'] = $overview;
        $item['genres'] = $genres;
        if ($primaryGenre === '') {
            unset($item['primary_genre']);
        } else {
            $item['primary_genre'] = $primaryGenre;
        }
        $item['year'] = $postedYear;
        $item['year_source'] = 'user';
        if ($saveEpisodeTitle) {
            $item['episode_title'] = $postedEpisodeTitle;
            if ($postedEpisodeTitle === '') {
                unset($item['episode_title_source']);
            } else {
                $item['episode_title_source'] = 'user';
            }
        }
        $item['notes'] = $storedNotes ?? '';
    } else {
        $tmdbId = (int) ($updated['tmdb_id'] ?? 0);
        if ($tmdbId > 0) {
            $mediaType = tmdb_item_media_type($updated);
            $titleMeta = (function_exists('cache_read_title_for')
                ? cache_read_title_for($tmdbId, $mediaType)
                : cache_read_title($tmdbId)) ?? ['tmdb_id' => $tmdbId, 'media_type' => $mediaType];
            $titleMeta['overview'] = $overview;
            $titleMeta['genres'] = $genres;
            if (function_exists('cache_write_title_for')) {
                cache_write_title_for($tmdbId, $titleMeta, $mediaType);
            } else {
                cache_write_title($tmdbId, $titleMeta);
            }
        }
        if (!function_exists('catalog_save_notes') || !catalog_save_notes('video', $id, $storedNotes)) {
            $error = 'Could not save notes. Check that cache/ is writable.';
            $editing = true;
            $item['notes'] = $storedNotes ?? '';
        } else {
            if (function_exists('app_log')) {
                app_log('title', 'Saved edits for “' . $displayTitle . '”.', ['id' => $id, 'genres' => count($genres), 'primary' => $primaryGenre !== '' ? 'yes' : 'no', 'notes' => $storedNotes !== null ? 'yes' : 'no']);
            }
            header('Location: ' . title_self_url($id, $gkey), true, 303);
            exit;
        }
    }
    }
}

if ($item !== null) {
    $item = library_heal_filename_year($id, $item);
}

$meta = null;
if ($item !== null && !empty($item['tmdb_id'])) {
    $failedEdit = !empty($editing) && (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
    if ($failedEdit && !empty($item['tmdb_local'])) {
        $meta = tmdb_meta_from_item($item);
    } elseif ($failedEdit) {
        $want = tmdb_item_media_type($item);
        $tmdbId = (int) $item['tmdb_id'];
        $meta = function_exists('cache_read_title_for')
            ? cache_read_title_for($tmdbId, $want)
            : (function_exists('cache_read_title') ? cache_read_title($tmdbId) : null);
    } else {
        $loaded = tmdb_persist_item_details($id, $item);
        $item = $loaded['item'];
        $meta = $loaded['meta'];
    }
}

if ($item !== null && $id !== '') {
    $promoted = library_promote_sole_genre($item);
    if (library_primary_genre($promoted) !== library_primary_genre($item)) {
        $saved = cache_update_item($id, static function (array $row): array {
            return library_promote_sole_genre($row);
        });
        $item = is_array($saved) ? $saved : $promoted;
    }
}

require app_view('detail');
