<?php
declare(strict_types=1);

/** @var bool $grokReady */
/** @var string $error */
/** @var string $step */
/** @var list<array<string, mixed>> $candidates */
/** @var list<array<string, mixed>> $results */
/** @var string $token */
/** @var int $pick */
/** @var array{title:string, year:?int, format:string}|null $chosen */

$grokReady = !empty($grokReady);
$error = (string) ($error ?? '');
$step = (string) ($step ?? 'upload');
$candidates = is_array($candidates ?? null) ? $candidates : [];
$results = is_array($results ?? null) ? $results : [];
$token = (string) ($token ?? '');
$pick = (int) ($pick ?? 0);
$chosen = is_array($chosen ?? null) ? $chosen : null;

render_start('Add a disc · Media Informant');
render_header(['section' => 'video']);
?>
<main class="page match-page disc-page">
  <a class="back" href="<?= h(app_href('video/index.php')) ?>">
    <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M15.5 5.5 9 12l6.5 6.5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
    Back
  </a>
  <header class="home-intro match-intro">
    <h1>Add a disc</h1>
    <p>Use a photo of the front or the back of the case. Grok reads a title, then the usual lookup fills in the catalog details.</p>
  </header>
  <?php if ($error !== ''): ?>
  <p class="form-banner is-error" role="alert"><?= h($error) ?></p>
  <?php endif; ?>

  <?php if (!$grokReady): ?>
  <section class="empty-state">
    <h1>Grok is required</h1>
    <p>Add a physical disc only when Config has an xAI API key. Digital files are still added by Refresh Source Folders.</p>
    <a class="btn btn-accent" href="<?= h(app_href('config/index.php')) ?>">Open Config</a>
  </section>
  <?php elseif ($step === 'candidates' && $candidates !== []): ?>
  <form class="disc-step" method="post" action="<?= h(app_href('video/disc.php')) ?>">
    <input type="hidden" name="action" value="lookup">
    <input type="hidden" name="token" value="<?= h($token) ?>">
    <p class="catalog-meta">Titles read from the case</p>
    <fieldset class="kind-filter">
      <legend class="visually-hidden">Choose a title</legend>
      <?php foreach ($candidates as $index => $row):
          $label = (string) ($row['title'] ?? '');
          $year = isset($row['year']) && is_numeric($row['year']) ? (int) $row['year'] : null;
          $format = function_exists('library_disc_format_label')
              ? library_disc_format_label((string) ($row['format'] ?? ''))
              : '';
          ?>
      <label class="kind-chip">
        <input type="radio" name="pick" value="<?= (int) $index ?>"<?= (int) $index === $pick ? ' checked' : '' ?>>
        <?= h($label) ?><?= $year !== null ? ' (' . h((string) $year) . ')' : '' ?><?= $format !== '' ? ' · ' . h($format) : '' ?>
      </label>
      <?php endforeach; ?>
    </fieldset>
    <p class="hint">Look up the selected title. The photo is not kept.</p>
    <button type="submit" class="btn btn-accent">Look up title</button>
  </form>
  <p class="hint"><a href="<?= h(app_href('video/disc.php')) ?>">Use a different photo</a></p>
  <?php elseif ($step === 'results' && $chosen !== null): ?>
  <p class="catalog-meta">Lookup for <?= h($chosen['title']) ?><?= $chosen['year'] !== null ? ' (' . h((string) $chosen['year']) . ')' : '' ?></p>
  <?php if ($results === []): ?>
  <section class="empty-state">
    <h1>No titles</h1>
    <p>Nothing matched that name. Add the disc with the title from the case, or try another photo.</p>
  </section>
  <?php else: ?>
  <ol class="match-list">
    <?php foreach ($results as $row):
        $tid = (int) ($row['tmdb_id'] ?? 0);
        $media = (string) ($row['media_type'] ?? 'movie') === 'tv' ? 'tv' : 'movie';
        $poster = poster_url(isset($row['poster_path']) && is_string($row['poster_path']) ? $row['poster_path'] : null);
        $overview = trim((string) ($row['overview'] ?? ''));
        if (strlen($overview) > 280) {
            $overview = substr($overview, 0, 277) . '...';
        }
        ?>
    <li>
      <form method="post" action="<?= h(app_href('video/disc.php')) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="token" value="<?= h($token) ?>">
        <input type="hidden" name="pick" value="<?= (int) $pick ?>">
        <input type="hidden" name="tmdb_id" value="<?= $tid ?>">
        <input type="hidden" name="media_type" value="<?= h($media) ?>">
        <button type="submit" class="match-choice">
          <span class="match-choice-poster" aria-hidden="true">
            <?php if ($poster): ?>
            <img src="<?= h($poster) ?>" alt="" width="92" height="138" loading="lazy" decoding="async">
            <?php else: ?>
            <span class="poster-fallback"><?= h(initial((string) ($row['title'] ?? ''))) ?></span>
            <?php endif; ?>
          </span>
          <span class="match-choice-body">
            <span class="match-choice-title"><?= h((string) ($row['title'] ?? '')) ?></span>
            <span class="match-choice-year">
              <?= !empty($row['year']) ? h((string) $row['year']) : 'Year unknown' ?>
              <span class="badge"><?= $media === 'tv' ? 'TV' : 'Movie' ?></span>
            </span>
            <?php if ($overview !== ''): ?>
            <span class="match-choice-overview"><?= h($overview) ?></span>
            <?php endif; ?>
          </span>
        </button>
      </form>
    </li>
    <?php endforeach; ?>
  </ol>
  <?php endif; ?>
  <form class="disc-step" method="post" action="<?= h(app_href('video/disc.php')) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="token" value="<?= h($token) ?>">
    <input type="hidden" name="pick" value="<?= (int) $pick ?>">
    <input type="hidden" name="tmdb_id" value="0">
    <button type="submit" class="btn">Add without a match</button>
  </form>
  <?php if ($token !== ''): ?>
  <p class="hint"><a href="<?= h(app_href('video/disc.php?token=' . rawurlencode($token))) ?>">Choose a different title</a></p>
  <?php endif; ?>
  <?php else: ?>
  <form class="disc-upload" method="post" action="<?= h(app_href('video/disc.php')) ?>" enctype="multipart/form-data" data-disc-cover novalidate>
    <input type="hidden" name="action" value="analyze">
    <section class="disc-upload-card">
      <h2>Case photo</h2>
      <label class="btn btn-ghost disc-file-btn">
        <input id="disc-cover" class="disc-file-input" data-disc-file type="file" name="cover" accept="image/*" capture="environment">
        <svg class="disc-file-touch" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true">
          <path fill="currentColor" d="M9 4.2h6l1.3 2.1H20a1.6 1.6 0 0 1 1.6 1.6v10.2A1.6 1.6 0 0 1 20 19.7H4a1.6 1.6 0 0 1-1.6-1.6V7.9A1.6 1.6 0 0 1 4 6.3h3.7L9 4.2Zm3 12.1a3.7 3.7 0 1 0 0-7.4 3.7 3.7 0 0 0 0 7.4Z"/>
          <circle cx="12" cy="12.6" r="1.35" fill="var(--card-bg)"/>
        </svg>
        <span class="disc-file-touch">Take photo</span>
        <span class="disc-file-desk">Browse</span>
      </label>
      <p class="disc-file-prompt" data-disc-prompt role="status" hidden></p>
      <p class="disc-file-status" data-disc-name>No photo yet</p>
      <ul class="disc-upload-notes">
        <li>An iOS device photo is converted to JPEG before it is read.</li>
        <li>Up to 8 MB. The photo is not saved.</li>
      </ul>
    </section>
    <button type="submit" class="btn btn-accent disc-upload-submit">Read the case</button>
  </form>
  <?php endif; ?>
</main>
<?php
render_end();
