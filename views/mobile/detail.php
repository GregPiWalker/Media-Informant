<?php
declare(strict_types=1);

/** @var array<string, mixed>|null $item */
/** @var array<string, mixed>|null $meta */
/** @var bool $editing */
/** @var string $error */

$found = is_array($item);
$display = 'Not found';
$year = null;
$overview = '';
$genres = [];
$genresStored = false;
$primaryGenre = '';
$cast = [];
$path = '';
$physical = false;
$discFormatLabel = '';
$status = 'unmatched';
$matchSource = 'none';
$poster = null;
$manual = false;
$itemId = '';
$sourceAbsent = false;
$ratingLabel = '';
$notes = '';
$watchedLabel = '';
$personalRating = null;
$editing = !empty($editing);
$error = (string) ($error ?? '');

if ($found) {
    $display = (string) ($item['display_title'] ?? $item['title'] ?? 'Untitled');
    $year = $item['year'] ?? null;
    $physical = function_exists('library_item_physical') && library_item_physical($item);
    if ($physical) {
        $path = 'physical disc';
        $discFormatLabel = function_exists('library_disc_format_label')
            ? library_disc_format_label(function_exists('library_disc_format') ? library_disc_format($item) : '')
            : '';
    } else {
        $path = format_source_path($item);
        if ($path === '') {
            $path = (string) ($item['filename'] ?? '');
        }
    }
    $status = library_item_status($item);
    $matchSource = library_match_source($item);
    $manual = $matchSource === 'manual';
    $itemId = (string) ($item['id'] ?? '');
    $sourceAbsent = function_exists('source_is_absent_for_item') && source_is_absent_for_item($item);
    $itemPoster = isset($item['poster_path']) && is_string($item['poster_path']) ? $item['poster_path'] : null;
    $userPoster = poster_is_local($itemPoster);
    $posterCleared = !empty($item['poster_cleared']);
    $poster = poster_url($itemPoster);
    if (array_key_exists('genres', $item) && is_array($item['genres'])) {
        $genres = cache_string_list($item['genres']);
        $genresStored = $genres !== [];
    }
    if (array_key_exists('overview', $item) && is_string($item['overview'])) {
        $overview = $item['overview'];
    }
    if (isset($item['notes']) && is_string($item['notes'])) {
        $notes = $item['notes'];
    }
    if (function_exists('format_watched_at')) {
        $watchedStamp = $item['watched_at'] ?? null;
        $watchedLabel = format_watched_at(is_numeric($watchedStamp) ? (int) $watchedStamp : null);
    }
    if (isset($item['personal_rating']) && is_numeric($item['personal_rating'])) {
        $personalNumber = (int) $item['personal_rating'];
        if ($personalNumber >= 1 && $personalNumber <= 5) {
            $personalRating = $personalNumber;
        }
    }

    if (is_array($meta)) {
        if ($display === '' && !empty($meta['title'])) {
            $display = (string) $meta['title'];
        }
        if (($item['year_source'] ?? '') !== 'user' && !empty($meta['year'])) {
            $year = (int) $meta['year'];
        }
        if (trim($overview) === '' && trim((string) ($meta['overview'] ?? '')) !== '') {
            $overview = (string) $meta['overview'];
        }
        if ($genres === []) {
            $genres = cache_string_list($meta['genres'] ?? []);
        }
        if (!$userPoster && !$posterCleared) {
            $poster = poster_url(isset($meta['poster_path']) && is_string($meta['poster_path']) ? $meta['poster_path'] : ($item['poster_path'] ?? null));
        }
        if (isset($meta['cast']) && is_array($meta['cast'])) {
            foreach ($meta['cast'] as $name) {
                if (is_string($name) && $name !== '') {
                    $cast[] = $name;
                }
            }
        }
    }
    if ($cast === [] && isset($item['cast']) && is_array($item['cast'])) {
        foreach ($item['cast'] as $name) {
            if (is_string($name) && $name !== '') {
                $cast[] = $name;
            }
        }
    }
    if (function_exists('tmdb_rating_text')) {
        $ratingLabel = tmdb_rating_text($meta, $item);
    }
    if ($editing && isset($editDraft) && is_array($editDraft)) {
        if (isset($editDraft['title']) && is_string($editDraft['title']) && $editDraft['title'] !== '') {
            $display = $editDraft['title'];
        }
        if (isset($editDraft['overview']) && is_string($editDraft['overview'])) {
            $overview = $editDraft['overview'];
        }
        if (isset($editDraft['genres']) && is_array($editDraft['genres'])) {
            $genres = $editDraft['genres'];
        }
        if (array_key_exists('year', $editDraft)) {
            $year = $editDraft['year'];
        }
        if (array_key_exists('notes', $editDraft)) {
            $notes = (string) $editDraft['notes'];
        }
    }
    $primaryCandidate = library_primary_genre($item);
    if ($editing && isset($editDraft) && is_array($editDraft) && array_key_exists('primary_genre', $editDraft)) {
        $primaryCandidate = library_posted_primary_genre((string) $editDraft['primary_genre'], $genres);
    }
    foreach ($genres as $genreName) {
        if (strcasecmp((string) $genreName, $primaryCandidate) === 0) {
            $primaryGenre = (string) $genreName;
            break;
        }
    }
}

$kind = $found ? library_item_kind($item) : 'movie';
$seasonNum = null;
$episodeNum = null;
$episodeTitle = '';
if ($found) {
    if (isset($item['season']) && $item['season'] !== '' && $item['season'] !== null) {
        $seasonNum = (int) $item['season'];
    }
    if (!$physical && function_exists('season_number_from_path')) {
        $folderSeason = season_number_from_path((string) ($item['path'] ?? ''));
        if ($folderSeason !== null) {
            $seasonNum = $folderSeason;
        }
    }
    if (isset($item['episode']) && $item['episode'] !== '' && $item['episode'] !== null) {
        $episodeNum = (int) $item['episode'];
    }
    $episodeIdentity = episode_display_identity($item);
    $episodeTitle = $episodeIdentity['title'];
    if ($episodeNum === null && $episodeIdentity['episode'] !== null) {
        $episodeNum = $episodeIdentity['episode'];
    }
}
$isEpisode = $kind === 'show' && ($seasonNum !== null || $episodeNum !== null || $episodeTitle !== '');
if ($isEpisode && $editing && isset($editDraft) && is_array($editDraft) && array_key_exists('episode_title', $editDraft)) {
    $episodeTitle = (string) $editDraft['episode_title'];
}
$runtimeLabel = '';
if (function_exists('tmdb_runtime_text')) {
    if ($isEpisode && is_array($item)) {
        $runtimeLabel = tmdb_runtime_label($item);
    } else {
        $runtimeLabel = tmdb_runtime_text(is_array($item) ? $item : null, is_array($meta ?? null) ? $meta : null);
    }
}
$showHeading = $display;
if ($isEpisode) {
    $showHeading .= ' - ' . ($year ? (string) $year : 'Year unknown');
}
$episodeCodeBits = [];
if ($seasonNum === 0) {
    $episodeCodeBits[] = 'Special Features';
} elseif ($seasonNum !== null) {
    $episodeCodeBits[] = 'Season ' . $seasonNum;
}
if ($episodeNum !== null) {
    $episodeCodeBits[] = 'Episode ' . $episodeNum;
}
$episodeCode = implode(' - ', $episodeCodeBits);
$lookupSource = $found ? (string) ($item['lookup_source'] ?? '') : '';
$scanService = 'TMDB';
if ($found && function_exists('catalog_item_scan_service')) {
    $resolvedService = catalog_item_scan_service($item);
    if ($resolvedService !== '') {
        $scanService = $resolvedService;
    }
}
$scanIsRiff = strcasecmp($scanService, 'RiffTrax') === 0;
$scanIsMst = strcasecmp($scanService, 'MST3K') === 0;
$filmYear = null;
if ($found && ($lookupSource === 'RiffTrax' || $lookupSource === 'MST3K') && isset($item['original_year']) && is_numeric($item['original_year'])) {
    $originalYear = (int) $item['original_year'];
    $shownYear = is_numeric($year) ? (int) $year : null;
    if ($shownYear === null || $originalYear !== $shownYear) {
        $filmYear = $originalYear;
    }
}
$riffPage = ($found && ($lookupSource === 'RiffTrax' || $lookupSource === 'MST3K') && function_exists('rifftrax_page_url'))
    ? rifftrax_page_url((string) ($item['detail_url'] ?? ''))
    : '';
$matchNote = '';
$matchClass = 'hint';
if ($found) {
    if ($status === 'unidentified') {
        if ($physical) {
            $matchNote = 'No catalog match was saved for this disc.';
        } elseif ($scanIsMst) {
            $matchNote = 'Not looked up yet. Scan unidentified titles to search MST3K, or match it from the menu.';
        } elseif ($scanIsRiff) {
            $matchNote = 'Not looked up yet. Scan unidentified titles to search RiffTrax, or match it from the menu.';
        } else {
            $matchNote = 'Not looked up yet. Scan unidentified titles to search TMDB, or match it from the menu.';
        }
        $matchClass = 'unmatched-note';
    } elseif ($status !== 'matched') {
        if ($physical) {
            $matchNote = 'No confident match. Showing the title read from the case.';
        } elseif ($scanIsMst) {
            $matchNote = 'No confident MST3K match. Showing the title parsed from the folder or filename.';
        } elseif ($scanIsRiff) {
            $matchNote = 'No confident RiffTrax match. Showing the title parsed from the folder or filename.';
        } else {
            $matchNote = 'No confident TMDB match. Showing the title parsed from the folder or filename.';
        }
        $matchClass = 'unmatched-note';
    } elseif ($matchSource === 'mst3k') {
        $matchNote = 'Matched from MST3K.';
    } elseif ($matchSource === 'rifftrax') {
        $matchNote = 'Matched from RiffTrax.';
    } elseif ($matchSource === 'manual' && $lookupSource === 'MST3K') {
        $matchNote = 'Matched by you from MST3K.';
    } elseif ($matchSource === 'manual' && $lookupSource === 'RiffTrax') {
        $matchNote = 'Matched by you from RiffTrax.';
    } elseif ($matchSource === 'manual') {
        $matchNote = $physical
            ? 'Matched by you from the disc case.'
            : 'Matched by you. Scan will keep this title.';
    } elseif ($matchSource === 'grok' && $lookupSource === 'MST3K') {
        $matchNote = 'Matched by Grok from MST3K. Scan will keep this title.';
    } elseif ($matchSource === 'grok' && $lookupSource === 'RiffTrax') {
        $matchNote = 'Matched by Grok from RiffTrax. Scan will keep this title.';
    } elseif ($matchSource === 'grok') {
        $matchNote = 'Matched by Grok. Scan will keep this title.';
    } elseif ($matchSource === 'direct') {
        $matchNote = 'Matched directly by TMDB.';
    }
}

$pageTitle = $found ? $display . ' · Media Informant' : 'Not found · Media Informant';
$gkey = (string) ($gkey ?? '');
$backHref = $gkey !== ''
    ? app_href('video/group.php?key=' . rawurlencode($gkey))
    : app_href('video/index.php');
$titleQs = $itemId !== '' ? ('id=' . rawurlencode($itemId) . ($gkey !== '' ? '&gkey=' . rawurlencode($gkey) : '')) : '';
$playFile = '';
$playButtons = '';
if ($found && !$physical && !$editing && $itemId !== '') {
    $playRel = trim(str_replace('\\', '/', (string) ($item['path'] ?? '')));
    if ($playRel !== '' && $playRel !== '.' && $playRel !== '/' && function_exists('play_detail_buttons')) {
        $playButtons = play_detail_buttons($itemId);
        if ($playButtons !== '') {
            $playFile = $itemId;
        }
    }
}
$playStage = $playFile !== '' && (
    (function_exists('kodi_enabled') && kodi_enabled())
    || (function_exists('play_client_is_ios') && play_client_is_ios())
);

render_start($pageTitle);
render_header(['section' => 'video']);
?>
<main class="page detail-page<?= $sourceAbsent ? ' is-source-absent' : '' ?>">
  <div class="detail-toolbar">
    <a class="back" href="<?= h($backHref) ?>">
      <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M15.5 5.5 9 12l6.5 6.5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
      Back
    </a>
    <?php if ($found && $itemId !== ''): ?>
    <div class="page-menu" data-menu>
      <button type="button" class="btn btn-icon" data-menu-btn aria-expanded="false" aria-controls="detail-menu" aria-haspopup="true" aria-label="Title actions">
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true">
          <path fill="currentColor" d="M4 6.75h16v1.8H4zm0 4.85h16v1.8H4zm0 4.85h16v1.8H4z"/>
        </svg>
      </button>
      <div class="page-menu-panel" id="detail-menu" data-menu-panel hidden role="menu" aria-label="Title actions">
        <?php if ($physical): ?>
        <?php if (!$editing): ?>
        <a class="page-menu-item" role="menuitem" href="<?= h(app_href('video/title.php?' . $titleQs . '&edit=1')) ?>">Edit Data</a>
        <?php endif; ?>
        <?php if (library_item_hidden($item)): ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="unhide">
          <button type="submit" class="page-menu-item" role="menuitem">Unhide</button>
        </form>
        <?php else: ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="hide">
          <button type="submit" class="page-menu-item" role="menuitem">Hide</button>
        </form>
        <?php endif; ?>
        <button type="button" class="page-menu-item" role="menuitem" data-disc-remove-open>Remove</button>
        <?php else: ?>
        <a class="page-menu-item" role="menuitem" href="<?= h(app_href('video/match.php?id=' . $itemId . ($gkey !== '' ? '&gkey=' . rawurlencode($gkey) : ''))) ?>">
          <?= $status === 'matched' ? 'Change match' : 'Match title' ?>
        </a>
        <?php if (!$editing): ?>
        <a class="page-menu-item" role="menuitem" href="<?= h(app_href('video/title.php?' . $titleQs . '&edit=1')) ?>">Edit Data</a>
        <?php endif; ?>
        <?php if ($status === 'matched' || $status === 'unmatched'): ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="clear_match">
          <button type="submit" class="page-menu-item" role="menuitem">Clear Match</button>
        </form>
        <?php endif; ?>
        <?php if (library_item_kind($item) !== 'show'): ?>
        <?php if (library_item_grouped($item)): ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="treat_individual">
          <button type="submit" class="page-menu-item" role="menuitem">Treat Individually</button>
        </form>
        <?php else: ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="treat_series">
          <button type="submit" class="page-menu-item" role="menuitem">Treat as Series</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
        <?php
        $folderHome = function_exists('folder_home_for_file') ? folder_home_for_file((string) ($item['path'] ?? '')) : '';
        $folderKind = ($folderHome !== '' && function_exists('folder_kind_for_file'))
            ? folder_kind_for_file((string) ($item['root'] ?? ''), (string) ($item['path'] ?? ''))
            : '';
        if ($folderHome !== ''):
        ?>
        <?php if ($folderKind === 'show'): ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="folder_as_movie">
          <button type="submit" class="page-menu-item" role="menuitem">Treat Folder as Movies</button>
        </form>
        <?php else: ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="folder_as_show">
          <button type="submit" class="page-menu-item" role="menuitem">Treat Folder as TV Show</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="exclude_parent">
          <button type="submit" class="page-menu-item" role="menuitem">Exclude Parent Dir</button>
        </form>
        <?php if (library_item_hidden($item)): ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="unhide">
          <button type="submit" class="page-menu-item" role="menuitem">Unhide</button>
        </form>
        <?php else: ?>
        <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" role="none">
          <input type="hidden" name="id" value="<?= h($itemId) ?>">
          <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
          <input type="hidden" name="action" value="hide">
          <button type="submit" class="page-menu-item" role="menuitem">Hide</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <?php if (!$found): ?>
  <section class="empty-state">
    <h1>Title not found</h1>
    <p>This item is not in the cached catalog. Scan again if the file still exists.</p>
    <a class="btn btn-accent" href="<?= h(app_href('video/index.php')) ?>">Back to Video</a>
  </section>
  <?php else: ?>
  <article class="detail<?= $editing ? ' is-editing' : '' ?>">
    <?php if ($error !== ''): ?>
    <p class="form-banner is-error" role="alert"><?= h($error) ?></p>
    <?php endif; ?>
    <div class="detail-stage<?= $playStage ? ' has-kodi has-play' : '' ?>"<?= $playFile !== '' ? ' data-play-stage="1"' : '' ?>>
    <div class="detail-poster poster">
      <?php if ($poster): ?>
      <img src="<?= h($poster) ?>" alt="" width="342" height="513" decoding="async">
      <?php else: ?>
      <div class="poster-fallback" aria-hidden="true">
        <span><?= h(initial($display)) ?></span>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($playButtons !== ''): ?>
    <div class="detail-kodi">
      <?= $playButtons ?>
    </div>
    <p class="form-banner detail-kodi-status" data-kodi-status hidden role="status"></p>
    <?php endif; ?>
    </div>

    <header class="detail-header">
      <?php if ($isEpisode): ?>
      <h1><?= h($showHeading) ?></h1>
      <?php if ($episodeCode !== ''): ?>
      <p class="detail-episode-code"><?= h($episodeCode) ?></p>
      <?php endif; ?>
      <?php if (!$editing && $episodeTitle !== ''): ?>
      <p class="detail-episode-title"><?= h($episodeTitle) ?></p>
      <?php endif; ?>
      <?php else: ?>
      <?php if (!$editing): ?>
      <h1><?= h($display) ?></h1>
      <?php endif; ?>
      <p class="detail-year"><?= $year ? h((string) $year) : 'Year unknown' ?><?php if ($filmYear !== null): ?> · Film <?= h((string) $filmYear) ?><?php endif; ?></p>
      <?php endif; ?>
      <?php if ($ratingLabel !== ''): ?>
      <p class="detail-rating"><?= $isEpisode ? 'Show rating ' : '' ?><?= h($ratingLabel) ?></p>
      <?php endif; ?>
      <?php if ($runtimeLabel !== ''): ?>
      <p class="detail-runtime"><?= h($runtimeLabel) ?></p>
      <?php endif; ?>
      <?php if ($physical && $discFormatLabel !== ''): ?>
      <p class="detail-format">Picture format: <?= h($discFormatLabel) ?></p>
      <?php endif; ?>
      <?php if ($watchedLabel !== ''): ?>
      <p class="detail-watched"><?= h($watchedLabel) ?></p>
      <form class="detail-clear-watched" method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>">
        <input type="hidden" name="id" value="<?= h($itemId) ?>">
        <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
        <input type="hidden" name="action" value="clear_watched">
        <button type="submit" class="btn btn-ghost">Clear last watched</button>
      </form>
      <?php endif; ?>
      <form class="detail-stars" method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>">
        <input type="hidden" name="id" value="<?= h($itemId) ?>">
        <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
        <input type="hidden" name="action" value="set_rating">
        <p class="detail-personal-label">Your rating</p>
        <div class="detail-star-row" role="group" aria-label="Your rating">
          <?php for ($star = 1; $star <= 5; $star++): ?>
          <button type="submit" class="detail-star<?= $personalRating !== null && $star <= $personalRating ? ' is-on' : '' ?>" name="personal_rating" value="<?= $star ?>" aria-label="Your rating <?= $star ?> of 5"<?= $personalRating === $star ? ' aria-pressed="true"' : '' ?>>★</button>
          <?php endfor; ?>
        </div>
        <?php if ($personalRating !== null): ?>
        <button type="submit" class="btn btn-ghost detail-star-clear" name="personal_rating" value="0">Clear</button>
        <?php endif; ?>
      </form>
      <?php if (library_item_hidden($item)): ?>
      <p class="hint"><?= $physical ? 'This disc is hidden from the catalog.' : 'This file is hidden from the catalog.' ?></p>
      <?php endif; ?>
    </header>

    <?php if ($editing): ?>
    <form class="detail-edit" method="post" enctype="multipart/form-data" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>">
      <input type="hidden" name="id" value="<?= h($itemId) ?>">
      <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
      <input type="hidden" name="action" value="save_data">
      <section class="detail-section">
        <h2>Title</h2>
        <label class="visually-hidden" for="edit-title">Title</label>
        <input id="edit-title" type="text" name="display_title" class="title-input folder-input" value="<?= h($display) ?>" maxlength="200" required autocomplete="off" spellcheck="false">
        <p class="hint"><?php if ($isEpisode): ?>This is the show name shown in the heading. It applies only to this file.<?php else: ?>This name is only for this file. Two files can share one TMDB match — for example Part 1 and Part 2 of the same movie.<?php endif; ?></p>
      </section>
      <?php if ($isEpisode): ?>
      <section class="detail-section">
        <h2>Episode title</h2>
        <label class="visually-hidden" for="edit-episode-title">Episode title</label>
        <input id="edit-episode-title" type="text" name="episode_title" class="title-input folder-input" value="<?= h($episodeTitle) ?>" maxlength="200" autocomplete="off" spellcheck="false">
        <p class="hint">This name is only for this episode and is shown under the season and episode number. Leave it blank to use the name from the filename.</p>
      </section>
      <?php endif; ?>
      <section class="detail-section">
        <h2>Year</h2>
        <label class="visually-hidden" for="edit-year">Year</label>
        <input id="edit-year" type="text" name="year" class="folder-input year-input" value="<?= h($year !== null && $year !== '' && $year !== '—' ? (string) $year : '') ?>" inputmode="numeric" maxlength="4" placeholder="Year" autocomplete="off" spellcheck="false">
      </section>
      <section class="detail-section">
        <h2>Poster</h2>
        <label class="visually-hidden" for="edit-poster">Poster image</label>
        <input id="edit-poster" type="file" name="poster" class="poster-file" accept="image/jpeg,image/png,image/webp,image/gif">
        <p class="hint">Choose a JPEG, PNG, WebP, or GIF to use as the poster. Leave this empty to keep the current image.</p>
        <?php if ($poster): ?>
        <label class="poster-remove">
          <input type="checkbox" name="remove_poster" value="1">
          Remove the current poster
        </label>
        <?php endif; ?>
      </section>
      <section class="detail-section detail-overview">
        <h2>Overview</h2>
        <label class="visually-hidden" for="edit-overview">Overview</label>
        <textarea id="edit-overview" name="overview" class="overview-input" rows="8" maxlength="8000"><?= h($overview) ?></textarea>
      </section>
      <section class="detail-section">
        <h2>Genres</h2>
        <p class="hint">Choose one primary genre, or leave none. A new match clears the primary.</p>
        <label class="genre-primary-none">
          <input type="radio" name="primary_genre" value="" data-genre-primary-none<?= $primaryGenre === '' ? ' checked' : '' ?>>
          No primary genre
        </label>
        <ul class="genre-edit" data-genre-list>
          <?php foreach ($genres as $genre): ?>
          <?php $genreIsPrimary = $primaryGenre !== '' && strcasecmp($genre, $primaryGenre) === 0; ?>
          <li class="genre-edit-row<?= $genreIsPrimary ? ' is-primary' : '' ?>" data-genre-row>
            <input type="hidden" name="genres[]" value="<?= h($genre) ?>">
            <label class="genre-primary">
              <input type="radio" name="primary_genre" value="<?= h($genre) ?>" aria-label="Primary genre <?= h($genre) ?>"<?= $genreIsPrimary ? ' checked' : '' ?>>
              <span>Primary</span>
            </label>
            <span class="genre-edit-label"><?= h($genre) ?></span>
            <button type="button" class="btn btn-ghost" data-remove-genre aria-label="Remove <?= h($genre) ?>">Remove</button>
          </li>
          <?php endforeach; ?>
        </ul>
        <div class="genre-add">
          <label class="visually-hidden" for="edit-genre">Add a genre</label>
          <input id="edit-genre" type="text" class="folder-input" data-genre-new maxlength="48" placeholder="Add a genre" autocomplete="off" autocapitalize="words" spellcheck="false">
          <button type="button" class="btn btn-ghost" data-add-genre>Add</button>
        </div>
        <?php
        $knownGenres = isset($library) && is_array($library) ? library_known_genres($library) : [];
        $knownJson = json_encode($knownGenres, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        ?>
        <script type="application/json" id="known-genres"><?= $knownJson !== false ? $knownJson : '[]' ?></script>
      </section>
      <section class="detail-section detail-notes">
        <h2>Notes</h2>
        <label class="visually-hidden" for="edit-notes">Notes</label>
        <textarea id="edit-notes" name="notes" class="overview-input detail-notes-input" rows="4" maxlength="8000"><?= h($notes) ?></textarea>
        <p class="hint">Plain text for this file. Leave this blank to leave notes off the page.</p>
      </section>
      <div class="detail-edit-actions">
        <button type="submit" class="btn btn-accent btn-block">Save</button>
        <a class="btn btn-ghost btn-block" href="<?= h(app_href('video/title.php?' . $titleQs)) ?>">Cancel</a>
      </div>
    </form>
    <?php else: ?>
    <section class="detail-section detail-overview">
      <h2>Overview</h2>
      <?php if ($overview !== ''): ?>
      <p class="overview"><?= h_paragraphs($overview) ?></p>
      <?php else: ?>
      <p class="overview is-empty"><?= $status === 'matched'
          ? 'No overview is cached for this title.'
          : 'No overview yet.' ?></p>
      <?php endif; ?>
    </section>
    <section class="detail-section">
      <h2>Genres</h2>
      <?php if ($genres !== []): ?>
      <?php
      $genreCanSet = false;
      if ($genresStored) {
          foreach ($genres as $genreName) {
              if ($primaryGenre === '' || strcasecmp((string) $genreName, $primaryGenre) !== 0) {
                  $genreCanSet = true;
                  break;
              }
          }
      }
      ?>
      <ul class="chip-list"<?php if ($genreCanSet): ?> data-genre-chips<?php endif; ?>>
        <?php foreach ($genres as $genre): ?>
        <?php $genreIsPrimary = $primaryGenre !== '' && strcasecmp((string) $genre, $primaryGenre) === 0; ?>
        <?php if ($genreCanSet && !$genreIsPrimary): ?>
        <li data-genre-chip="<?= h((string) $genre) ?>" tabindex="0" aria-haspopup="menu" aria-controls="genre-chip-menu"><?= h((string) $genre) ?></li>
        <?php else: ?>
        <li<?= $genreIsPrimary ? ' class="is-primary"' : '' ?>><?= h((string) $genre) ?><?php if ($genreIsPrimary): ?><span class="visually-hidden">, primary genre</span><?php endif; ?></li>
        <?php endif; ?>
        <?php endforeach; ?>
      </ul>
      <?php if ($genreCanSet): ?>
      <div class="col-panel" id="genre-chip-menu" data-genre-menu hidden role="menu" aria-label="Genre">
        <button type="button" class="page-menu-item" role="menuitem" data-genre-set-primary>Set as primary genre</button>
      </div>
      <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>" data-genre-primary-form hidden>
        <input type="hidden" name="id" value="<?= h($itemId) ?>">
        <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
        <input type="hidden" name="action" value="set_primary">
        <input type="hidden" name="primary_genre" value="" data-genre-primary-value>
      </form>
      <?php endif; ?>
      <?php else: ?>
      <p class="overview is-empty">No genres.</p>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($cast !== []): ?>
    <section class="detail-section">
      <h2>Cast</h2>
      <ul class="cast">
        <?php foreach ($cast as $name): ?>
        <li><?= h($name) ?></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <?php if (!$editing && trim($notes) !== ''): ?>
    <section class="detail-section detail-notes">
      <h2>Notes</h2>
      <p class="detail-notes-text"><?= h($notes) ?></p>
    </section>
    <?php endif; ?>

    <?php if ($sourceAbsent): ?>
    <p class="absent-banner">Source folder is absent. This title stays in the catalog until the drive is mounted again, or you remove the source in Config.</p>
    <?php endif; ?>
    <?php
    $shareCommand = $found && !$physical && preg_match('/^[a-f0-9]{16}$/', $itemId) === 1 && $path !== '';
    $shareValue = '';
    if ($shareCommand && is_array($item) && function_exists('source_share_path')) {
        $shareBuilt = source_share_path($item);
        if (!empty($shareBuilt['ok']) && is_string($shareBuilt['path'] ?? null)) {
            $shareValue = $shareBuilt['path'];
        }
    }
    ?>
    <p class="file-path<?= $sourceAbsent ? ' is-absent' : '' ?>"<?php if ($shareCommand): ?> data-share-path="<?= h($itemId) ?>" data-share-url="<?= h(app_href('video/share-path.php')) ?>"<?php if ($shareValue !== ''): ?> data-share-value="<?= h($shareValue) ?>"<?php endif; ?> tabindex="0" aria-haspopup="menu" aria-controls="share-path-menu"<?php endif; ?>><?= h($path) ?></p>
    <?php if ($shareCommand): ?>
    <div class="col-panel share-menu" id="share-path-menu" data-share-menu hidden role="menu" aria-label="File path">
      <button type="button" class="page-menu-item" role="menuitem" data-share-copy>Copy file-share path</button>
    </div>
    <div class="share-toast" data-share-toast hidden role="status" aria-live="polite"></div>
    <?php endif; ?>
    <?php if ($matchNote !== ''): ?>
    <p class="<?= h($matchClass) ?> detail-match"><?= h($matchNote) ?></p>
    <?php endif; ?>
    <?php if ($riffPage !== ''): ?>
    <p class="hint detail-match"><a href="<?= h($riffPage) ?>" rel="noopener noreferrer">Open on RiffTrax</a></p>
    <?php endif; ?>
  </article>
  <?php if ($physical && $itemId !== ''): ?>
  <div class="overlay" data-overlay="disc-remove" hidden>
    <div class="overlay-backdrop" data-overlay-dismiss></div>
    <button type="button" class="overlay-close" data-overlay-dismiss aria-label="Close">
      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
    </button>
    <div class="overlay-pane" role="dialog" aria-modal="true" aria-labelledby="disc-remove-title">
      <h2 id="disc-remove-title">Remove this disc from the catalog?</h2>
      <p>This removes the disc and its metadata.</p>
      <form method="post" action="<?= h(app_href('video/title.php?' . $titleQs)) ?>">
        <input type="hidden" name="id" value="<?= h($itemId) ?>">
        <?php if ($gkey !== ''): ?><input type="hidden" name="gkey" value="<?= h($gkey) ?>"><?php endif; ?>
        <input type="hidden" name="action" value="remove">
        <div class="disc-confirm-actions">
          <button type="submit" class="btn btn-accent" name="confirm" value="yes">Yes</button>
          <button type="button" class="btn" data-overlay-dismiss>No</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</main>
<?php
render_end();
