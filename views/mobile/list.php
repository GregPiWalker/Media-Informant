<?php
declare(strict_types=1);

/** @var list<CatalogRecord> $records */
/** @var list<CatalogGroup> $groups */
/** @var CatalogSchema $schema */
/** @var CatalogPreferences $prefs */
/** @var list<array{id?: string, label?: string}> $categoryList */
/** @var bool $categoryHasNone */
/** @var array<string, list<CatalogGroup>> $genreGroups */
/** @var int|null $scannedAt */
/** @var string $dbError */

function catalog_thumb(CatalogRecord $record, string $size): string
{
    $class = 'catalog-thumb catalog-thumb-' . $size;
    if ($record->poster) {
        return '<span class="' . $class . '"><img src="' . h($record->poster) . '" alt="" loading="lazy" decoding="async"></span>';
    }
    return '<span class="' . $class . ' poster-fallback" aria-hidden="true"><span>' . h(initial($record->title)) . '</span></span>';
}

function catalog_source_attr(CatalogRecord $record): string
{
    return $record->sourceAbsent ? ' data-source-absent="1"' : '';
}

function catalog_genre_cell(CatalogRecord $record): string
{
    if ($record->genres === []) {
        return h((string) ($record->cells['genres'] ?? '—'));
    }
    $primary = $record->primaryGenre;
    $parts = [];
    foreach ($record->genres as $genre) {
        $name = (string) $genre;
        $text = h($name);
        if ($primary !== '' && strcasecmp($name, $primary) === 0) {
            $text = '<span class="genre-primary-name">' . $text . '<span class="visually-hidden">, primary genre</span></span>';
        }
        $parts[] = $text;
    }
    return implode(', ', $parts);
}

function catalog_watch_attr(CatalogRecord $record): string
{
    $flag = $record->watchedAt !== null && $record->watchedAt > 0 ? 'yes' : 'no';
    return ' data-watched="' . $flag . '"';
}

function catalog_group_card_watch_attr(CatalogGroup $group): string
{
    foreach ($group->members as $member) {
        if ($member->watchedAt !== null && $member->watchedAt > 0) {
            return ' data-watched="yes"';
        }
    }
    return ' data-watched="no"';
}

function catalog_thumb_button(CatalogRecord $record, string $size, string $label, string $extra = '', string $buttonClass = ''): string
{
    $bits = [];
    if ($extra !== '') {
        $bits[] = $extra;
    } else {
        $bits[] = $record->kind === 'show' ? 'TV show' : ($record->kind === 'documentary' ? 'Documentary' : 'Movie');
    }
    $year = $record->cells['year'] ?? '';
    $genres = $record->cells['genres'] ?? '';
    if ($year !== '' && $year !== '—') {
        $bits[] = $year;
    }
    if ($genres !== '' && $genres !== '—') {
        $bits[] = $genres;
    }
    $caption = implode(' · ', $bits);
    $class = 'poster-expand' . ($buttonClass !== '' ? ' ' . $buttonClass : '');
    return '<button type="button" class="' . $class . '" data-poster-open'
        . ' data-poster-src="' . h((string) ($record->poster ?? '')) . '"'
        . ' data-poster-title="' . h($label) . '"'
        . ' data-poster-caption="' . h($caption) . '"'
        . ' data-poster-initial="' . h(initial($label)) . '"'
        . ' aria-label="View poster for ' . h($label) . '">'
        . catalog_thumb($record, $size)
        . '</button>';
}

function catalog_cat_attr(CatalogRecord $record): string
{
    return $record->category !== '' ? $record->category : 'none';
}

function catalog_sort_attrs(CatalogRecord $record): string
{
    $out = '';
    foreach ($record->sortKeys as $key => $val) {
        $out .= ' data-sort-' . h((string) $key) . '="' . h($val) . '"';
    }
    $picture = $record->picture !== '' ? $record->picture : 'flat';
    return $out . ' data-picture="' . h($picture) . '"';
}

function catalog_personal_html(?int $rating, bool $inline = false): string
{
    if ($rating === null || $rating < 1) {
        return '';
    }
    $n = min(5, $rating);
    $stars = str_repeat('★', $n) . str_repeat('☆', 5 - $n);
    $class = $inline ? 'personal-badge personal-inline' : 'personal-badge';
    return '<span class="' . $class . '" aria-label="Your rating ' . $n . ' of 5">' . $stars . '</span>';
}

function catalog_list_meta_cells(CatalogRecord $record, ?string $formatLabel = null, ?int $personal = null, ?string $watchedLabel = null): void
{
    $format = $formatLabel ?? (string) ($record->cells['format'] ?? '—');
    if ($format === '') {
        $format = '—';
    }
    $stars = $personal ?? $record->personalRating;
    $personalHtml = catalog_personal_html($stars);
    if ($personalHtml === '') {
        $personalHtml = '—';
    }
    $watched = $watchedLabel ?? (string) ($record->cells['watched'] ?? '—');
    if ($watched === '') {
        $watched = '—';
    }
    echo '<td data-col="year">' . h((string) ($record->cells['year'] ?? '')) . '</td>';
    echo '<td data-col="status">' . h((string) ($record->cells['status'] ?? '')) . '</td>';
    echo '<td data-col="genres">' . catalog_genre_cell($record) . '</td>';
    echo '<td data-col="format">' . h($format) . '</td>';
    echo '<td data-col="personal">' . $personalHtml . '</td>';
    echo '<td data-col="watched">' . h($watched) . '</td>';
}

function catalog_list_blank_meta(): void
{
    echo '<td data-col="year"></td><td data-col="status"></td><td data-col="genres"></td><td data-col="format"></td><td data-col="personal"></td><td data-col="watched"></td>';
}

function catalog_play_button(string $id, bool $full = false): string
{
    if ($id === '' || preg_match('/^[a-f0-9]{16}$/', $id) !== 1 || !function_exists('play_attr_html')) {
        return '';
    }
    $attrs = play_attr_html($id);
    if ($attrs === '') {
        return '';
    }
    $engines = function_exists('play_markup_engines') ? play_markup_engines() : [];
    $visible = false;
    $default = function_exists('play_default_id') ? play_default_id() : '';
    $aria = 'Play';
    $kodiAttrs = '';
    foreach ($engines as $engine) {
        $eid = (string) ($engine['id'] ?? '');
        if (!empty($engine['available'])) {
            $visible = true;
        }
        if ($default !== '' && $eid === $default) {
            $aria = (string) ($engine['label'] ?? $aria);
        }
        if ($eid === 'kodi' && !empty($engine['available'])) {
            $kodiAttrs = ' data-kodi-play data-kodi-id="' . h($id) . '" data-kodi-url="' . h((string) play_engine_url('kodi')) . '"';
        }
    }
    if ($default === '' || $aria === 'Play') {
        foreach ($engines as $engine) {
            if ((string) ($engine['client'] ?? '') === 'ios') {
                $aria = (string) ($engine['label'] ?? 'Play in VLC');
                break;
            }
        }
    }
    $needs = $visible ? '' : ' data-play-needs-ios';
    $class = 'btn btn-ghost catalog-row-play catalog-play-compact';
    if ($full) {
        $class .= ' catalog-play-wide';
    }
    return '<button type="button" class="' . $class . '" data-play-control' . $attrs . $kodiAttrs . $needs
        . ' aria-label="' . h($aria) . '">Play</button>';
}

/** @param array<string, string> $keys */
function catalog_sort_attr_map(array $keys): string
{
    $out = '';
    foreach ($keys as $key => $val) {
        $out .= ' data-sort-' . h((string) $key) . '="' . h((string) $val) . '"';
    }
    return $out;
}

/** @param array<string, mixed> $facts */
function catalog_poster_badge(CatalogGroup $group, array $facts): string
{
    if ($group->isPartMovie()) {
        $count = (int) ($facts['parts'] ?? count($group->members));
        return $count . ' ' . ($count === 1 ? 'part' : 'parts');
    }
    if ($group->isSeries()) {
        $seasons = (int) ($facts['seasons'] ?? 0);
        if ($seasons > 0) {
            return $seasons . ' ' . ($seasons === 1 ? 'season' : 'seasons');
        }
        $episodes = (int) ($facts['episodes'] ?? 0);
        return $episodes . ' eps';
    }
    $head = $group->head;
    if ($head->status === 'unidentified') {
        return 'Unidentified';
    }
    if ($head->status !== 'matched') {
        return 'Unmatched';
    }
    if ($head->matchSource === 'grok') {
        return 'Grok';
    }
    if ($head->matchSource === 'manual') {
        return 'Manual';
    }
    return '';
}

/**
 * Nested list rows stay out of the table until that group is opened.
 */
function catalog_list_stash(string $id, string $html): void
{
    static $chunks = [];
    if ($id === '' && $html === '') {
        $out = implode('', $chunks);
        $chunks = [];
        echo $out;
        return;
    }
    if ($id === '' || trim($html) === '') {
        return;
    }
    $chunks[] = '<template data-stash="' . h($id) . '"><table><tbody>' . $html . '</tbody></table></template>';
}

/**
 * Parent row for movies that share a folder under a video root.
 * Children are indented like episodes under a season.
 *
 * @param array<string, mixed> $entry
 */
function catalog_render_list_folder(array $entry): void
{
    $id = (string) ($entry['id'] ?? '');
    $label = (string) ($entry['label'] ?? '');
    $count = (int) ($entry['count'] ?? 0);
    $noun = $count === 1 ? 'movie' : 'movies';
    $category = (string) ($entry['category'] ?? '');
    if ($category === '') {
        $category = 'none';
    }
    $search = (string) ($entry['search'] ?? '');
    $sortKeys = is_array($entry['sortKeys'] ?? null) ? $entry['sortKeys'] : [];
    ?>
    <tr class="catalog-season" data-group="<?= h($id) ?>" data-kind="movie" data-category="<?= h($category) ?>" data-search="<?= h($search) ?>" data-picture="<?= h((string) ($entry['picture'] ?? 'flat')) ?>"<?= catalog_sort_attr_map($sortKeys) ?>>
      <td data-col="poster"></td>
      <td data-col="title">
        <div class="catalog-folder-head">
          <button type="button" class="expand-btn" data-expand="<?= h($id) ?>" aria-expanded="false" aria-label="Show <?= h($label) ?>">
            <span class="expand-caret" aria-hidden="true"></span>
          </button>
          <a class="catalog-group-link" href="<?= h(app_href('video/group.php?key=' . rawurlencode($id))) ?>">
            <span class="catalog-row-title"><?= h($label) ?></span>
            <span class="episode-count"><?= $count ?> <?= $noun ?></span>
          </a>
        </div>
      </td>
      <?php catalog_list_blank_meta(); ?>
    </tr>
    <?php
}

function catalog_render_list_folder_child(CatalogGroup $group, string $parentId): void
{
    $head = $group->head;
    if ($group->isPartMovie()) {
        $partMembers = $group->members;
        usort($partMembers, static function (CatalogRecord $a, CatalogRecord $b): int {
            return catalog_part_number($a->partLabel) <=> catalog_part_number($b->partLabel);
        });
        $label = $head->seriesTitle !== '' ? $head->seriesTitle : $head->title;
        $count = count($partMembers);
        ?>
    <tr class="catalog-episode" hidden data-nest="1" data-group="<?= h($group->id) ?>" data-parent="<?= h($parentId) ?>" data-kind="<?= h(catalog_filter_kind($head)) ?>" data-category="<?= h(catalog_cat_attr($head)) ?>" data-search="<?= h($group->search()) ?>"<?= catalog_source_attr($head) ?><?= catalog_group_sort_attrs($group) ?>>
      <td data-col="poster"></td>
      <td data-col="title">
        <div class="catalog-group-cell">
          <?= catalog_thumb_button($head, 'sm', $label, $count . ' parts', 'catalog-inline-poster') ?>
          <button type="button" class="expand-btn" data-expand="<?= h($group->id) ?>" aria-expanded="false" aria-label="Show parts">
            <span class="expand-caret" aria-hidden="true"></span>
          </button>
          <a class="catalog-group-link" href="<?= h(app_href('video/' . catalog_group_href($group))) ?>">
            <span class="catalog-row-title"><?= h($label) ?></span>
            <span class="episode-count"><?= (int) $count ?> <?= $count === 1 ? 'part' : 'parts' ?></span>
          </a>
        </div>
      </td>
      <?php catalog_list_meta_cells($head, catalog_group_format_label($group), catalog_group_best_personal($group), catalog_watched_label(catalog_group_watched_stamp($group))); ?>
    </tr>
        <?php
        ob_start();
        foreach ($partMembers as $record):
            $partName = $record->partLabel !== '' ? $record->partLabel : $record->title;
            ?>
    <tr class="catalog-part" hidden data-nest="2" data-card data-parent="<?= h($group->id) ?>" data-kind="<?= h(catalog_filter_kind($record)) ?>" data-category="<?= h(catalog_cat_attr($record)) ?>" data-search="<?= h($record->search) ?>"<?= catalog_source_attr($record) ?><?= catalog_watch_attr($record) ?><?= catalog_sort_attrs($record) ?>>
      <td data-col="poster"></td>
      <td data-col="title">
        <div class="catalog-group-cell">
          <?= catalog_thumb_button($record, 'sm', $partName, '', 'catalog-inline-poster') ?>
          <a class="catalog-row-link catalog-row-title" href="<?= h(app_href('video/' . catalog_group_href($group))) ?>"><?= h($partName) ?></a>
          <?= catalog_personal_html($record->personalRating, true) ?>
          <?= catalog_play_button(catalog_record_play_id($record)) ?>
        </div>
      </td>
      <?php catalog_list_meta_cells($record); ?>
    </tr>
        <?php endforeach;
        catalog_list_stash($group->id, (string) ob_get_clean());
        return;
    }
    ?>
    <tr class="catalog-episode" hidden data-nest="1" data-card data-parent="<?= h($parentId) ?>" data-kind="<?= h(catalog_filter_kind($head)) ?>" data-category="<?= h(catalog_cat_attr($head)) ?>" data-search="<?= h($head->search) ?>"<?= catalog_source_attr($head) ?><?= catalog_watch_attr($head) ?><?= catalog_sort_attrs($head) ?>>
      <td data-col="poster"></td>
      <td data-col="title">
        <div class="catalog-group-cell">
          <?= catalog_thumb_button($head, 'sm', $head->title, '', 'catalog-inline-poster') ?>
          <a class="catalog-row-link" href="<?= h($head->href) ?>">
            <span class="catalog-row-title"><?= h($head->title) ?></span>
          </a>
          <?= catalog_personal_html($head->personalRating, true) ?>
          <?= catalog_play_button(catalog_record_play_id($head)) ?>
        </div>
      </td>
      <?php catalog_list_meta_cells($head, catalog_group_format_label($group), catalog_group_best_personal($group), catalog_watched_label(catalog_group_watched_stamp($group))); ?>
    </tr>
    <?php
}

render_start('Video · Media Informant');
render_header(['search' => true, 'section' => 'video', 'branches' => true]);

$fileCount = count($records);
$groupCount = count($groups);
$view = $prefs->view;
$genreFocus = isset($genreFocus) ? (string) $genreFocus : '';
$shownFiles = $fileCount;
if ($genreFocus !== '') {
    $shownFiles = 0;
    foreach ($groups as $shownGroup) {
        $shownFiles += count($shownGroup->members);
    }
}
$kodiOn = function_exists('kodi_enabled') && kodi_enabled();
$posterChoices = [
    ['title', 'asc', 'Title A–Z'],
    ['title', 'desc', 'Title Z–A'],
    ['year', 'desc', 'Year newest'],
    ['year', 'asc', 'Year oldest'],
    ['rating', 'desc', 'Rating high'],
    ['rating', 'asc', 'Rating low'],
    ['added', 'desc', 'Date added newest'],
    ['added', 'asc', 'Date added oldest'],
    ['personal', 'desc', 'Your rating high'],
    ['personal', 'asc', 'Your rating low'],
    ['format', 'asc', 'Format A–Z'],
    ['format', 'desc', 'Format Z–A'],
];
?>
<main class="page">
  <?php if (!empty($dbError)): ?>
  <p class="form-banner is-error" role="alert"><?= h($dbError) ?></p>
  <?php endif; ?>
  <?php if ($fileCount === 0): ?>
  <section class="empty-state">
    <div class="empty-art" aria-hidden="true">
      <svg viewBox="0 0 64 64" width="64" height="64">
        <rect x="8" y="12" width="48" height="40" rx="6" fill="none" stroke="currentColor" stroke-width="2"/>
        <path d="M16 12v40M48 12v40M8 24h8M8 40h8M48 24h8M48 40h8" fill="none" stroke="currentColor" stroke-width="2"/>
        <path d="M28 26l14 8-14 8V26z" fill="currentColor"/>
      </svg>
    </div>
    <h1>Your library is empty</h1>
    <p>Set video folders in Config, save them, then choose Refresh Source Folders. Browsing never walks the disk on its own.</p>
    <a class="btn btn-accent" href="<?= h(app_href('config/index.php')) ?>">Open Config</a>
  </section>
  <?php else: ?>
  <style>
    <?php
    $filterCssIds = settings_category_ids($categoryList);
    if (!empty($categoryHasNone)) {
        $filterCssIds[] = 'none';
    }
    foreach ($filterCssIds as $catId):
        ?>
    .catalog:not([data-categories~="<?= h($catId) ?>"]) [data-category="<?= h($catId) ?>"] { display: none !important; }
    <?php endforeach; ?>
  </style>
  <div class="catalog" data-catalog data-view="<?= h($view) ?>" data-view-rendered="<?= h($view) ?>" data-cols="<?= h($prefs->colsAttr()) ?>" data-sort="<?= h($prefs->sort) ?>" data-dir="<?= h($prefs->dir) ?>" data-poster-sort="<?= h($prefs->posterSort) ?>" data-poster-dir="<?= h($prefs->posterDir) ?>" data-genre-sort="<?= h($prefs->genreSort) ?>" data-browse="<?= h($prefs->browse === 'list' ? 'list' : 'poster') ?>"<?php if ($genreFocus !== ''): ?> data-genre="<?= h($genreFocus) ?>"<?php endif; ?> data-kinds="<?= h($prefs->kindsAttr()) ?>" data-categories="<?= h($prefs->categoriesAttr()) ?>" data-picture="<?= h($prefs->picture) ?>" data-watched="yes no" data-kodi="<?= $kodiOn ? '1' : '0' ?>" data-watch-url="<?= h(app_href('video/watch.php')) ?>">
    <?php if (!empty($unscannedRoots)): ?>
    <div class="catalog-scan-hint">
      <p class="form-banner" role="status">
        Present source<?= count($unscannedRoots) === 1 ? '' : 's' ?> with no video files in the catalog:
        <?= h(implode(', ', $unscannedRoots)) ?>.
        Use Refresh Source Folders on the Video tab in Config while the folder is Present, then Scan to look up titles.
      </p>
      <a class="btn btn-accent" href="<?= h(app_href('config/index.php?tab=video')) ?>">Open Config</a>
    </div>
    <?php endif; ?>
    <div class="catalog-toolbar">
      <p class="catalog-meta">
        <?= (int) $groupCount ?> <?= $groupCount === 1 ? 'title' : 'titles' ?>
        <?php if ($shownFiles !== $groupCount): ?>
        · <?= (int) $shownFiles ?> files
        <?php endif; ?>
        · <?= h(format_scanned_at($scannedAt)) ?>
      </p>
      <nav class="view-switch" aria-label="Catalog view">
        <?php foreach (['list' => 'List', 'poster' => 'Poster', 'genre' => 'Genre'] as $id => $label): ?>
        <button type="button" class="view-switch-btn<?= $view === $id ? ' is-active' : '' ?>" data-catalog-view="<?= h($id) ?>"<?= $view === $id ? ' aria-current="true"' : '' ?>><?= h($label) ?></button>
        <?php endforeach; ?>
      </nav>
      <div class="kind-filter" role="group" aria-label="Filter by type">
        <label class="kind-chip">
          <input type="checkbox" data-kind-filter="movie"<?= $prefs->showsKind('movie') ? ' checked' : '' ?>>
          Movies
        </label>
        <label class="kind-chip">
          <input type="checkbox" data-kind-filter="show"<?= $prefs->showsKind('show') ? ' checked' : '' ?>>
          TV Shows
        </label>
        <label class="kind-chip">
          <input type="checkbox" data-kind-filter="documentary"<?= $prefs->showsKind('documentary') ? ' checked' : '' ?>>
          Documentaries
        </label>
        <label class="kind-chip">
          <input type="checkbox" data-kind-filter="disc"<?= $prefs->showsKind('disc') ? ' checked' : '' ?>>
          Discs
        </label>
        <?php if ($view === 'poster'): ?>
        <button type="button" class="kind-chip catalog-sort-btn" data-sort-open aria-haspopup="true" aria-controls="sort-panel" aria-expanded="false">Sort</button>
        <?php elseif ($view === 'genre'): ?>
        <button type="button" class="kind-chip<?= $prefs->genreSort === 'alpha' ? ' is-active' : '' ?>" data-genre-sort="alpha" aria-pressed="<?= $prefs->genreSort === 'alpha' ? 'true' : 'false' ?>">A–Z</button>
        <button type="button" class="kind-chip<?= $prefs->genreSort === 'count' ? ' is-active' : '' ?>" data-genre-sort="count" aria-pressed="<?= $prefs->genreSort === 'count' ? 'true' : 'false' ?>">Most titles</button>
        <?php endif; ?>
      </div>
      <?php
      $pictureFilters = ['all', '3d', 'flat'];
      foreach (catalog_picture_filters_present($groups) as $pictureToken) {
          if (!in_array($pictureToken, $pictureFilters, true)) {
              $pictureFilters[] = $pictureToken;
          }
      }
      if (!in_array($prefs->picture, $pictureFilters, true)) {
          $pictureFilters[] = $prefs->picture;
      }
      ?>
      <p class="form-banner catalog-kodi-status" data-catalog-kodi-status hidden role="status"></p>
      <div class="kind-filter" role="group" aria-label="Picture format" data-picture-filters>
        <?php foreach ($pictureFilters as $pictureToken):
            $pictureOn = $prefs->picture === $pictureToken;
            ?>
        <button type="button" class="kind-chip<?= $pictureOn ? ' is-active' : '' ?>" data-picture-filter="<?= h($pictureToken) ?>" aria-pressed="<?= $pictureOn ? 'true' : 'false' ?>"><?= h(catalog_picture_filter_label($pictureToken)) ?></button>
        <?php endforeach; ?>
      </div>
      <?php if ($categoryList !== [] || !empty($categoryHasNone)): ?>
      <div class="kind-filter" role="group" aria-label="Filter by category">
        <?php foreach ($categoryList as $category):
            $cid = (string) ($category['id'] ?? '');
            if ($cid === '') {
                continue;
            }
            ?>
        <label class="kind-chip">
          <input type="checkbox" data-category-filter="<?= h($cid) ?>"<?= $prefs->showsCategory($cid) ? ' checked' : '' ?>>
          <?= h((string) ($category['label'] ?? $cid)) ?>
        </label>
        <?php endforeach; ?>
        <?php if (!empty($categoryHasNone)): ?>
        <label class="kind-chip">
          <input type="checkbox" data-category-filter="none"<?= $prefs->showsCategory('none') ? ' checked' : '' ?>>
          Uncategorized
        </label>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <?php if ($view === 'poster'): ?>
      <div class="col-panel" id="sort-panel" data-sort-panel hidden role="menu" aria-label="Sort posters">
        <?php foreach ($posterChoices as $posterChoice):
            $choice = $posterChoice[0];
            $choiceDir = $posterChoice[1];
            $choiceLabel = $posterChoice[2];
            $choiceOn = $prefs->posterSort === $choice && $prefs->posterDir === $choiceDir;
            ?>
        <button type="button" class="col-option sort-option<?= $choiceOn ? ' is-active' : '' ?>" data-poster-choice="<?= h($choice) ?>" data-poster-dir="<?= h($choiceDir) ?>" role="menuitemradio" aria-checked="<?= $choiceOn ? 'true' : 'false' ?>">
          <?= h($choiceLabel) ?>
        </button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($genreFocus !== ''): ?>
    <div class="genre-focus">
      <button type="button" class="btn btn-ghost" data-catalog-view="genre">Genres</button>
      <h1><?= h($genreFocus) ?></h1>
    </div>
    <?php if ($groups === []): ?>
    <p class="hint genre-hint">No titles in <?= h($genreFocus) ?>.</p>
    <?php endif; ?>
    <?php endif; ?>
    <?php
    $continueRows = ($view === 'list' || $view === 'poster') ? catalog_continue_entries($groups) : [];
    if ($continueRows !== []):
    ?>
    <section class="continue-watching" data-continue-rail aria-label="Continue watching">
      <h2>Continue watching</h2>
      <div class="continue-row">
        <?php foreach ($continueRows as $continueRow):
            $continueHref = app_href('video/' . (string) $continueRow['href']);
            $continueTitle = (string) $continueRow['title'];
            $continueSub = (string) ($continueRow['sub'] ?? '');
            $continuePoster = (string) ($continueRow['poster'] ?? '');
            $continuePlay = (string) ($continueRow['play_id'] ?? '');
            $continueWatch = (string) ($continueRow['watch_id'] ?? '');
            $continueWhen = function_exists('format_watched_at') ? format_watched_at((int) $continueRow['watched_at']) : '';
            ?>
        <article class="continue-card" data-continue data-card data-quick data-kind="<?= h((string) $continueRow['kind']) ?>" data-category="<?= h((string) $continueRow['category']) ?>" data-picture="<?= h((string) $continueRow['picture']) ?>" data-search="<?= h((string) $continueRow['search']) ?>" data-watched="yes" data-watch-ids="<?= h($continueWatch) ?>" data-quick-title="<?= h($continueTitle) ?>" data-quick-year="<?= h((string) $continueRow['year']) ?>" data-quick-blurb="<?= h((string) $continueRow['blurb']) ?>" data-quick-play="<?= h($continuePlay) ?>" data-quick-href="<?= h($continueHref) ?>">
          <a class="continue-link" href="<?= h($continueHref) ?>">
            <?php if ($continuePoster !== ''): ?>
            <img src="<?= h($continuePoster) ?>" alt="" width="92" height="138" loading="lazy" decoding="async">
            <?php else: ?>
            <span class="continue-fallback" aria-hidden="true"><?= h(initial($continueTitle)) ?></span>
            <?php endif; ?>
            <span class="continue-title"><?= h($continueTitle) ?></span>
            <?php if ($continueSub !== ''): ?>
            <span class="continue-sub"><?= h($continueSub) ?></span>
            <?php endif; ?>
          </a>
          <?php if ($continueWhen !== ''): ?>
          <p class="continue-when"><?= h($continueWhen) ?></p>
          <?php endif; ?>
          <?= catalog_play_button($continuePlay, true) ?>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>
    <p class="empty-search" hidden data-search-empty>No titles match that search.</p>

    <?php if ($view === 'list'): ?>
    <section class="catalog-layout" data-layout="list">
      <div class="catalog-table-wrap">
        <div class="col-panel" id="col-panel" data-col-panel hidden>
          <?php foreach ($schema->columns as $column): ?>
          <label class="col-option">
            <input type="checkbox" data-col-id="<?= h($column->id) ?>"<?= $prefs->shows($column->id) ? ' checked' : '' ?><?= $column->required ? ' disabled' : '' ?>>
            <?= h($column->label) ?><?= $column->required ? ' (always on)' : '' ?>
          </label>
          <?php endforeach; ?>
        </div>
        <table class="catalog-table">
          <thead data-list-head>
            <tr>
              <?php foreach ($schema->columns as $column): ?>
              <th scope="col" data-col="<?= h($column->id) ?>">
                <?php if ($column->sortable()): ?>
                <button type="button" class="sort-btn" data-sort="<?= h($column->id) ?>">
                  <?= h($column->label) ?>
                  <span class="sort-ind" data-sort-ind="<?= h($column->id) ?>"></span>
                </button>
                <?php else: ?>
                <span class="sort-label"><?= h($column->label) ?></span>
                <?php endif; ?>
              </th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody data-list-body>
            <?php
            $listEntries = catalog_list_entries($groups, $prefs);
            foreach ($listEntries as $entry):
                if (($entry['type'] ?? '') === 'folder') {
                    catalog_render_list_folder($entry);
                    ob_start();
                    foreach ($entry['groups'] as $folderGroup) {
                        catalog_render_list_folder_child($folderGroup, (string) $entry['id']);
                    }
                    catalog_list_stash((string) $entry['id'], (string) ob_get_clean());
                    continue;
                }
                $group = $entry['group'];
                $head = $group->head;
                $series = $group->isSeries();
                $partMovie = $group->isPartMovie();
                $clusters = $series && !$partMovie ? $group->episodeClusters() : [];
                $epCount = $clusters !== [] ? count($clusters) : count($group->members);
                $partMembers = $partMovie ? $group->members : [];
                if ($partMovie) {
                    usort($partMembers, static function (CatalogRecord $a, CatalogRecord $b): int {
                        return catalog_part_number($a->partLabel) <=> catalog_part_number($b->partLabel);
                    });
                }
                ?>
            <?php if ($partMovie): ?>
            <tr class="catalog-group" data-group="<?= h($group->id) ?>" data-kind="<?= h(catalog_filter_kind($head)) ?>" data-category="<?= h(catalog_cat_attr($head)) ?>" data-search="<?= h($group->search()) ?>"<?= catalog_source_attr($head) ?><?= catalog_group_sort_attrs($group) ?>>
              <td data-col="poster"><?= catalog_thumb_button($head, 'sm', $head->seriesTitle !== '' ? $head->seriesTitle : $head->title, count($partMembers) . ' parts') ?></td>
              <td data-col="title">
                <div class="catalog-group-cell">
                  <button type="button" class="expand-btn" data-expand="<?= h($group->id) ?>" aria-expanded="false" aria-label="Show parts">
                    <span class="expand-caret" aria-hidden="true"></span>
                  </button>
                  <a class="catalog-group-link" href="<?= h(app_href('video/' . catalog_group_href($group))) ?>">
                    <span class="catalog-row-title"><?= h($head->seriesTitle !== '' ? $head->seriesTitle : $head->title) ?></span>
                    <span class="episode-count"><?= count($partMembers) ?> <?= count($partMembers) === 1 ? 'part' : 'parts' ?></span>
                  </a>
                  <?= catalog_personal_html(catalog_group_best_personal($group), true) ?>
                  <?= catalog_play_button((string) catalog_group_facts($group)['play_id']) ?>
                </div>
              </td>
              <?php catalog_list_meta_cells($head, catalog_group_format_label($group), catalog_group_best_personal($group), catalog_watched_label(catalog_group_watched_stamp($group))); ?>
            </tr>
            <?php
            ob_start();
            foreach ($partMembers as $record):
                $partName = $record->partLabel !== '' ? $record->partLabel : $record->title;
                ?>
            <tr class="catalog-part" hidden data-nest="1" data-card data-parent="<?= h($group->id) ?>" data-kind="<?= h(catalog_filter_kind($record)) ?>" data-category="<?= h(catalog_cat_attr($record)) ?>" data-search="<?= h($record->search) ?>"<?= catalog_source_attr($record) ?><?= catalog_watch_attr($record) ?><?= catalog_sort_attrs($record) ?>>
              <td data-col="poster"></td>
              <td data-col="title">
                <div class="catalog-group-cell">
                  <?= catalog_thumb_button($record, 'sm', $partName, '', 'catalog-inline-poster') ?>
                  <a class="catalog-row-link catalog-row-title" href="<?= h(app_href('video/' . catalog_group_href($group))) ?>"><?= h($partName) ?></a>
                  <?= catalog_personal_html($record->personalRating, true) ?>
                  <?= catalog_play_button(catalog_record_play_id($record)) ?>
                </div>
              </td>
              <?php catalog_list_meta_cells($record); ?>
            </tr>
            <?php endforeach;
            catalog_list_stash($group->id, (string) ob_get_clean());
            ?>
            <?php elseif ($series): ?>
            <tr class="catalog-group" data-group="<?= h($group->id) ?>" data-kind="<?= h(catalog_filter_kind($head)) ?>" data-category="<?= h(catalog_cat_attr($head)) ?>" data-search="<?= h($group->search()) ?>"<?= catalog_source_attr($head) ?><?= catalog_group_sort_attrs($group) ?>>
              <td data-col="poster"><?= catalog_thumb_button($head, 'sm', $head->seriesTitle, ((int) $epCount) . ' ' . ($epCount === 1 ? 'episode' : 'episodes')) ?></td>
              <td data-col="title">
                <div class="catalog-group-cell">
                  <button type="button" class="expand-btn" data-expand="<?= h($group->id) ?>" aria-expanded="false" aria-label="Show episodes">
                    <span class="expand-caret" aria-hidden="true"></span>
                  </button>
                  <a class="catalog-group-link" href="<?= h(app_href('video/' . catalog_group_href($group))) ?>">
                    <span class="catalog-row-title"><?= h($head->seriesTitle) ?></span>
                    <span class="episode-count"><?= (int) $epCount ?> <?= $epCount === 1 ? 'episode' : 'episodes' ?></span>
                  </a>
                  <?= catalog_personal_html(catalog_group_best_personal($group), true) ?>
                  <?= catalog_play_button((string) catalog_group_facts($group)['play_id']) ?>
                </div>
              </td>
              <?php catalog_list_meta_cells($head, catalog_group_format_label($group), catalog_group_best_personal($group), catalog_watched_label(catalog_group_watched_stamp($group))); ?>
            </tr>
            <?php
            ob_start();
            foreach ($group->seasonGroups() as $seasonGroup):
                $seasonClusters = $seasonGroup['clusters'];
                $seasonCount = count($seasonClusters);
                $seasonSearch = [];
                $seasonPicture = [];
                foreach ($seasonClusters as $seasonCluster) {
                    foreach ($seasonCluster['parts'] as $seasonPart) {
                        $seasonSearch[] = $seasonPart->search;
                        $pictureBits = $seasonPart->picture === '' ? [] : explode(' ', $seasonPart->picture);
                        foreach ($pictureBits as $pictureToken) {
                            if ($pictureToken !== '') {
                                $seasonPicture[$pictureToken] = true;
                            }
                        }
                    }
                }
                // These clusters are the Series/Season folders, so there is no separate season row.
                $directFolders = CatalogGroup::clustersAreSeasonFolders($seasonClusters);
                $clusterParent = $directFolders ? $group->id : $seasonGroup['id'];
                if (!$directFolders):
                ?>
            <tr class="catalog-season" hidden data-nest="1" data-group="<?= h($seasonGroup['id']) ?>" data-parent="<?= h($group->id) ?>" data-kind="<?= h(catalog_filter_kind($head)) ?>" data-category="<?= h(catalog_cat_attr($head)) ?>" data-search="<?= h(implode(' ', $seasonSearch)) ?>" data-picture="<?= h(catalog_picture_token_list($seasonPicture)) ?>"<?= catalog_source_attr($head) ?>>
              <td data-col="poster"></td>
              <td data-col="title">
                <button type="button" class="expand-btn" data-expand="<?= h($seasonGroup['id']) ?>" aria-expanded="false" aria-label="Show <?= h($seasonGroup['label']) ?>">
                  <span class="expand-caret" aria-hidden="true"></span>
                  <span class="catalog-row-title"><?= h($seasonGroup['label']) ?></span>
                  <span class="episode-count"><?= (int) $seasonCount ?> <?= $seasonCount === 1 ? 'episode' : 'episodes' ?></span>
                </button>
              </td>
              <?php catalog_list_blank_meta(); ?>
            </tr>
            <?php endif;
            if (!$directFolders) {
                ob_start();
            }
            foreach ($seasonClusters as $cluster):
                $parts = $cluster['parts'];
                $first = $parts[0];
                $multi = count($parts) > 1;
                $namedParts = $multi && catalog_is_named_part($first->partLabel);
                $epHref = $namedParts
                    ? catalog_episode_parts_href($group->id, $first->episodeGroupKey)
                    : catalog_file_href_from_group($first, $group->id);
                $clusterSearch = $first->search;
                if ($directFolders) {
                    $clusterBits = [];
                    foreach ($parts as $record) {
                        $clusterBits[] = $record->search;
                    }
                    $clusterSearch = implode(' ', $clusterBits);
                }
                ?>
            <?php if ($multi):
                // A Series/Season folder row is a nest-1 header, like Season. Its parts sit one step deeper.
                // A real multi-part episode stays nest 2 so its parts can sit at nest 3.
                $rowNest = $directFolders ? 1 : 2;
                $partNest = $directFolders ? 2 : 3;
                ?>
            <tr class="catalog-episode" hidden data-nest="<?= (int) $rowNest ?>" data-group="<?= h($cluster['id']) ?>" data-parent="<?= h($clusterParent) ?>" data-kind="<?= h(catalog_filter_kind($first)) ?>" data-category="<?= h(catalog_cat_attr($first)) ?>" data-search="<?= h($clusterSearch) ?>"<?= catalog_source_attr($first) ?><?= catalog_sort_attrs($first) ?>>
              <td data-col="poster"></td>
              <td data-col="title">
                <div class="catalog-group-cell">
                  <?= catalog_thumb_button($first, 'sm', $cluster['label'], count($parts) . ' parts', 'catalog-inline-poster') ?>
                  <?php if ($directFolders): ?>
                  <button type="button" class="expand-btn catalog-tree-btn" data-expand="<?= h($cluster['id']) ?>" aria-expanded="false" aria-label="Show parts">
                    <span class="expand-caret" aria-hidden="true"></span>
                    <span class="catalog-row-title"><?= h($cluster['label']) ?></span>
                    <span class="episode-count"><?= count($parts) ?> parts</span>
                  </button>
                  <?php else: ?>
                  <?= catalog_episode_num_html($first->listEpisodeNumber()) ?>
                  <button type="button" class="expand-btn" data-expand="<?= h($cluster['id']) ?>" aria-expanded="false" aria-label="Show parts">
                    <span class="expand-caret" aria-hidden="true"></span>
                  </button>
                  <a class="catalog-group-link" href="<?= h(app_href('video/' . $epHref)) ?>">
                    <span class="catalog-row-title"><?= h($cluster['label']) ?></span>
                    <span class="episode-count"><?= count($parts) ?> parts</span>
                  </a>
                  <?php endif; ?>
                </div>
              </td>
              <?php catalog_list_meta_cells($first, null, null, catalog_watched_label(catalog_records_latest_watch($parts))); ?>
            </tr>
            <?php
            ob_start();
            foreach ($parts as $record):
                $partName = $record->partLabel !== '' ? $record->partLabel : $record->episodeLabel;
                ?>
            <tr class="catalog-part" hidden data-nest="<?= (int) $partNest ?>" data-card data-parent="<?= h($cluster['id']) ?>" data-kind="<?= h(catalog_filter_kind($record)) ?>" data-category="<?= h(catalog_cat_attr($record)) ?>" data-search="<?= h($record->search) ?>"<?= catalog_source_attr($record) ?><?= catalog_watch_attr($record) ?><?= catalog_sort_attrs($record) ?>>
              <td data-col="poster"></td>
              <td data-col="title">
                <div class="catalog-group-cell">
                  <?= catalog_thumb_button($record, 'sm', $partName, '', 'catalog-inline-poster') ?>
                  <a class="catalog-row-link catalog-row-title" href="<?= h(app_href('video/' . ($namedParts ? $epHref : catalog_file_href_from_group($record, $group->id)))) ?>"><?= h($partName) ?></a>
                  <?= catalog_personal_html($record->personalRating, true) ?>
                  <?= catalog_play_button(catalog_record_play_id($record)) ?>
                </div>
              </td>
              <?php catalog_list_meta_cells($record); ?>
            </tr>
            <?php endforeach;
            catalog_list_stash((string) $cluster['id'], (string) ob_get_clean());
            ?>
            <?php else:
                $rowNest = $directFolders ? 1 : 2;
                ?>
            <tr class="catalog-episode" hidden data-nest="<?= (int) $rowNest ?>" data-card data-parent="<?= h($clusterParent) ?>" data-kind="<?= h(catalog_filter_kind($first)) ?>" data-category="<?= h(catalog_cat_attr($first)) ?>" data-search="<?= h($clusterSearch) ?>"<?= catalog_source_attr($first) ?><?= catalog_watch_attr($first) ?><?= catalog_sort_attrs($first) ?>>
              <td data-col="poster"></td>
              <td data-col="title">
                <div class="catalog-group-cell">
                  <?= catalog_thumb_button($first, 'sm', $cluster['label'], '', 'catalog-inline-poster') ?>
                  <a class="catalog-row-link" href="<?= h(app_href('video/' . $epHref)) ?>">
                    <?php if (!$directFolders): ?>
                    <?= catalog_episode_num_html($first->listEpisodeNumber()) ?>
                    <?php endif; ?>
                    <span class="catalog-row-title"><?= h($cluster['label']) ?></span>
                  </a>
                  <?= catalog_personal_html($first->personalRating, true) ?>
                  <?= catalog_play_button(catalog_record_play_id($first)) ?>
                </div>
              </td>
              <?php catalog_list_meta_cells($first); ?>
            </tr>
            <?php endif; ?>
            <?php endforeach;
            if (!$directFolders) {
                catalog_list_stash((string) $seasonGroup['id'], (string) ob_get_clean());
            }
            endforeach;
            catalog_list_stash($group->id, (string) ob_get_clean());
            ?>
            <?php else: ?>
            <tr data-card data-kind="<?= h(catalog_filter_kind($head)) ?>" data-category="<?= h(catalog_cat_attr($head)) ?>" data-search="<?= h($head->search) ?>"<?= catalog_source_attr($head) ?><?= catalog_watch_attr($head) ?><?= catalog_group_sort_attrs($group) ?>>
              <td data-col="poster">
                <?= catalog_thumb_button($head, 'sm', $head->title) ?>
              </td>
              <td data-col="title">
                <div class="catalog-group-cell">
                  <a class="catalog-row-link catalog-row-title" href="<?= h($head->href) ?>"><?= h($head->title) ?></a>
                  <?= catalog_personal_html($head->personalRating, true) ?>
                  <?= catalog_play_button(catalog_record_play_id($head)) ?>
                </div>
              </td>
              <?php catalog_list_meta_cells($head, catalog_group_format_label($group), catalog_group_best_personal($group), catalog_watched_label(catalog_group_watched_stamp($group))); ?>
            </tr>
            <?php endif; ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="catalog-stashes" hidden><?php catalog_list_stash('', ''); ?></div>
    </section>
    <?php endif; ?>

    <?php if ($view === 'poster'): ?>
    <section class="catalog-layout" data-layout="poster">
      <div class="poster-grid" data-poster-grid>
        <?php
        $posterBucket = '';
        foreach ($groups as $group):
            $head = $group->head;
            $facts = catalog_group_facts($group);
            $title = (string) $facts['title'];
            $bucket = catalog_poster_bucket($group, $prefs->posterSort);
            $badge = catalog_poster_badge($group, $facts);
            $cardHref = app_href('video/' . (string) $facts['href']);
            if ($bucket !== $posterBucket):
                $posterBucket = $bucket;
                ?>
        <h2 class="poster-bucket" data-poster-bucket><?= h($bucket) ?></h2>
            <?php endif; ?>
        <a class="card" href="<?= h($cardHref) ?>" data-card data-quick data-kind="<?= h(catalog_filter_kind($head)) ?>" data-category="<?= h(catalog_cat_attr($head)) ?>" data-search="<?= h($group->search()) ?>"<?= catalog_source_attr($head) ?><?= catalog_group_card_watch_attr($group) ?><?= catalog_group_sort_attrs($group) ?> data-sort-rating="<?= h((string) $facts['rating_key']) ?>" data-sort-added="<?= h((string) $facts['added_key']) ?>"<?= catalog_poster_bucket_attrs($group) ?> data-quick-title="<?= h($title) ?>" data-quick-year="<?= h((string) $facts['year']) ?>" data-quick-rating="<?= h((string) $facts['rating_label']) ?>" data-quick-blurb="<?= h((string) $facts['blurb']) ?>" data-quick-play="<?= h((string) $facts['play_id']) ?>" data-watch-ids="<?= h((string) $facts['watch_ids']) ?>" data-quick-seasons="<?= (int) $facts['seasons'] ?>" data-quick-episodes="<?= (int) $facts['episodes'] ?>" data-quick-parts="<?= (int) $facts['parts'] ?>" data-quick-href="<?= h($cardHref) ?>">
          <div class="poster">
            <?php if ($head->poster): ?>
            <img src="<?= h($head->poster) ?>" alt="" width="342" height="513" loading="lazy" decoding="async">
            <?php else: ?>
            <div class="poster-fallback" aria-hidden="true">
              <span><?= h(initial($title)) ?></span>
            </div>
            <?php endif; ?>
            <div class="card-meta">
              <h2 class="card-title"><?= h($title) ?></h2>
              <p class="card-year">
                <?= $head->cells['year'] !== '—' ? h($head->cells['year']) : 'Year unknown' ?>
                <?php if ($badge !== ''): ?>
                <span class="badge"><?= h($badge) ?></span>
                <?php endif; ?>
                <?php if ((int) $facts['personal'] > 0): ?>
                <?= catalog_personal_html((int) $facts['personal']) ?>
                <?php endif; ?>
              </p>
            </div>
          </div>
        </a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($view === 'genre'): ?>
    <section class="catalog-layout" data-layout="genre">
      <?php if ($genreGroups === []): ?>
      <p class="hint genre-hint">No titles to group.</p>
      <?php else: ?>
      <p class="hint genre-hint">A series appears once per genre. Unmatched files land in Uncategorized. Scan or match titles to fill genres.</p>
      <div class="genre-index" data-genre-index>
        <?php
        $genreBase = app_href('video/index.php');
        $genreBrowse = $prefs->browse === 'list' ? 'list' : 'poster';
        foreach ($genreGroups as $genre => $rail):
            $genreFields = catalog_genre_card_fields((string) $genre, $rail);
            $thumbs = catalog_genre_thumbs($rail);
            $genreHref = $genreBase . '?genre=' . rawurlencode((string) $genre) . '&view=' . $genreBrowse;
            ?>
        <a class="genre-index-card" href="<?= h($genreHref) ?>" data-genre-card data-genre-name="<?= h((string) $genre) ?>" data-genre-base="<?= h($genreBase) ?>" data-count="<?= count($rail) ?>" data-kinds="<?= h($genreFields['kinds']) ?>" data-categories="<?= h($genreFields['categories']) ?>" data-picture="<?= h((string) ($genreFields['picture'] ?? 'flat')) ?>" data-search="<?= h($genreFields['search']) ?>">
          <div class="genre-thumbs" data-n="<?= count($thumbs) ?>">
            <?php foreach ($thumbs as $thumb): ?>
              <?php if ($thumb['poster'] !== ''): ?>
              <img src="<?= h($thumb['poster']) ?>" alt="" loading="lazy" decoding="async">
              <?php else: ?>
              <span class="genre-thumb-fallback" aria-hidden="true"><?= h($thumb['initial']) ?></span>
              <?php endif; ?>
            <?php endforeach; ?>
          </div>
          <span class="genre-index-name"><?= h((string) $genre) ?></span>
          <span class="genre-index-count"><?= count($rail) ?> <?= count($rail) === 1 ? 'title' : 'titles' ?></span>
        </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <div class="quick-sheet" data-quick-sheet hidden role="dialog" aria-modal="true" aria-labelledby="quick-sheet-title">
      <button type="button" class="quick-sheet-backdrop" data-quick-close tabindex="-1" aria-label="Close"></button>
      <div class="quick-sheet-panel">
        <h2 id="quick-sheet-title" data-quick-title></h2>
        <p class="quick-sheet-meta" data-quick-meta></p>
        <p class="quick-sheet-blurb" data-quick-blurb hidden></p>
        <div class="quick-sheet-actions">
          <button type="button" class="btn btn-accent catalog-play-compact" data-play-control<?= function_exists('play_attr_html') ? play_attr_html('') : '' ?> hidden>Play</button>
          <p class="form-banner quick-sheet-status" data-kodi-status hidden role="status"></p>
          <a class="btn btn-ghost" data-quick-details href="#">Details</a>
          <button type="button" class="btn btn-ghost" data-quick-watch>Mark watched</button>
          <button type="button" class="btn btn-ghost" data-quick-close>Close</button>
        </div>
      </div>
    </div>
    <div class="section-nav" data-section-nav>
      <button type="button" class="section-nav-btn section-nav-prev" data-section-dir="prev" aria-label="Previous section">
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M6 14l6-6 6 6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
      </button>
      <button type="button" class="section-nav-btn section-nav-next" data-section-dir="next" aria-label="Next section">
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M6 10l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
      </button>
    </div>
  </div>
  <?php endif; ?>
</main>
<?php
render_end();
