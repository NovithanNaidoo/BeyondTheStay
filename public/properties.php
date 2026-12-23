<?php
/**
 * Search results.
 *
 * Filters are read from the query string so a result set can be
 * bookmarked, shared, and reached with the back button. Everything is
 * bound as a parameter - the WHERE clause is assembled from fixed
 * fragments, never from user input.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$q = trim((string) ($_GET['q'] ?? ''));

/*
 * The home page hero sends `max`; the filter panel on this page sends
 * `max_price`. Accept both rather than silently dropping a budget the
 * visitor has already set - landing here with their filter ignored is
 * worse than having two parameter names.
 */
$maxPrice = filter_input(INPUT_GET, 'max_price', FILTER_VALIDATE_FLOAT)
         ?: filter_input(INPUT_GET, 'max', FILTER_VALIDATE_FLOAT)
         ?: null;

/*
 * Checked by VALUE, not by isset(). The hero's select submits nsfas=""
 * for "Any", and isset() on an empty string is true - which would have
 * quietly filtered every result down to NSFAS-accredited homes for a
 * visitor who asked for no such thing.
 */
$nsfas   = ($_GET['nsfas']   ?? '') === '1';
$instant = ($_GET['instant'] ?? '') === '1';

/*
 * Note what is NOT in the default filter: verified_at IS NOT NULL. Hiding
 * unverified homes entirely makes an empty site look like a broken one on
 * a fresh install, and it removes the visitor's ability to decide for
 * themselves. They are shown, and clearly marked as unverified instead.
 */
$where  = ["p.status = 'published'"];
$params = [];

if ($q !== '') {
    $where[] = '(p.title LIKE ? OR p.city LIKE ? OR p.suburb LIKE ? OR p.near_institution LIKE ?)';
    $term = '%' . $q . '%';
    array_push($params, $term, $term, $term, $term);
}
if ($maxPrice !== null) { $where[] = 'p.monthly_rent <= ?'; $params[] = $maxPrice; }
if ($nsfas)             { $where[] = 'p.nsfas_accredited = 1'; }
if ($instant)           { $where[] = 'p.instant_book = 1'; }

$properties    = [];
$databaseError = false;

try {
    $stmt = db()->prepare(
        'SELECT p.*, u.first_name AS landlord_name
         FROM properties p
         JOIN users u ON u.id = p.landlord_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY p.instant_book DESC, p.rating DESC, p.monthly_rent ASC'
    );
    $stmt->execute($params);
    $properties = $stmt->fetchAll();
} catch (Throwable) {
    $databaseError = true;
}

$hasFilters = $q !== '' || $maxPrice !== null || $nsfas || $instant;

$pageTitle = 'Find a home';
require dirname(__DIR__) . '/app/includes/header.php';
?>

<div class="wrap page-head">
  <p class="bts-eyebrow section__eyebrow">Student accommodation</p>
  <h1 class="bts-display">Find a place that fits.</h1>
</div>

<section class="section">
  <div class="wrap">
    <div class="search-layout">

      <aside class="filters">
        <form method="get" action="<?= e(url('properties.php')) ?>">
          <div class="filters__head">
            <h2 class="bts-display filters__title">Filter</h2>
            <?php if ($hasFilters): ?>
              <a href="<?= e(url('properties.php')) ?>">Clear</a>
            <?php endif; ?>
          </div>

          <div class="field">
            <label class="bts-eyebrow" for="q">Location or institution</label>
            <input id="q" type="search" name="q" value="<?= e($q) ?>"
                   placeholder="City, suburb or campus">
          </div>

          <div class="field">
            <div class="field__row">
              <label class="bts-eyebrow" for="max_price">Maximum monthly rent</label>
              <span class="field__value">
                <span id="filterMaxOut"><?= e(money($maxPrice ?? 12000)) ?></span>
              </span>
            </div>
            <input id="max_price" type="range" name="max_price"
                   min="2000" max="12000" step="250"
                   value="<?= e((string) ($maxPrice ?? 12000)) ?>"
                   data-money-out="filterMaxOut"
                   aria-label="Maximum monthly rent in rand">
          </div>

          <label class="check">
            <input type="checkbox" name="nsfas" value="1" <?= $nsfas ? 'checked' : '' ?>>
            NSFAS accredited only
          </label>

          <label class="check">
            <input type="checkbox" name="instant" value="1" <?= $instant ? 'checked' : '' ?>>
            Instant book only
          </label>

          <button class="btn btn--primary btn--block" type="submit"
                  style="margin-top:20px">Apply filters</button>
        </form>
      </aside>

      <div>
        <p class="results-count">
          <b><?= count($properties) ?></b>
          <?= count($properties) === 1 ? 'home' : 'homes' ?><?= $hasFilters ? ' match your filters' : '' ?>
        </p>

        <?php if ($databaseError): ?>
          <div class="empty-state">
            <h3 class="bts-display">Database not set up yet</h3>
            <p>Run <code>php database/install.php</code> to create the tables and load the sample homes.</p>
          </div>

        <?php elseif (!$properties): ?>
          <div class="empty-state">
            <h3 class="bts-display">Nothing matches that</h3>
            <p>Try raising the budget, or searching a wider area.</p>
            <?php if ($hasFilters): ?>
              <p><a class="btn btn--outline" href="<?= e(url('properties.php')) ?>">Clear all filters</a></p>
            <?php endif; ?>
          </div>

        <?php else: ?>
          <div class="listing-grid">
            <?php foreach ($properties as $property): ?>
              <?php
                $amenities = json_decode((string) $property['amenities_json'], true) ?: [];
                $chips     = array_slice($amenities, 0, 3);
                $moreCount = max(0, count($amenities) - count($chips));
              ?>
              <article class="listing-card">
                <div class="listing-card__media">
                  <img src="<?= e(property_image($property['cover_image'])) ?>"
                       alt="<?= e($property['title']) ?>, <?= e($property['suburb']) ?>"
                       loading="lazy" width="640" height="420">

                  <?php if ($property['verified_at'] !== null): ?>
                    <span class="badge-inspected">
                      <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><path d="M9 12l2 2 4-4"/><circle cx="12" cy="12" r="9"/></svg>
                      Verified
                    </span>
                  <?php else: ?>
                    <span class="badge-unconfirmed">Not yet verified</span>
                  <?php endif; ?>
                </div>

                <div class="listing-card__body">
                  <div class="listing-card__head">
                    <h3 class="bts-display listing-card__name">
                      <a href="<?= e(url('property.php?id=' . (int) $property['id'])) ?>"><?= e($property['title']) ?></a>
                    </h3>
                    <p class="listing-card__price">
                      <b><?= e(money($property['monthly_rent'])) ?></b>
                      <span>per month</span>
                    </p>
                  </div>

                  <p class="listing-card__meta">
                    <?= e($property['suburb']) ?> &middot; <?= e($property['city']) ?>
                  </p>

                  <p class="listing-card__walk">
                    <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/></svg>
                    Near <?= e($property['near_institution']) ?>
                  </p>

                  <ul class="chips">
                    <?php if ($property['nsfas_accredited']): ?><li class="chip">NSFAS</li><?php endif; ?>
                    <?php if ($property['instant_book']): ?><li class="chip">Instant book</li><?php endif; ?>
                    <?php foreach ($chips as $amenity): ?>
                      <li class="chip"><?= e((string) $amenity) ?></li>
                    <?php endforeach; ?>
                    <?php if ($moreCount > 0): ?>
                      <li class="chip chip--more"
                          title="<?= e(implode(', ', array_slice($amenities, 3))) ?>">+<?= $moreCount ?> more</li>
                    <?php endif; ?>
                  </ul>

                  <p class="listing-card__foot">
                    Deposit <?= e(money($property['deposit_amount'])) ?> &middot;
                    <?= (int) $property['available_rooms'] ?> room<?= (int) $property['available_rooms'] === 1 ? '' : 's' ?> available
                  </p>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

    </div>
  </div>
</section>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
