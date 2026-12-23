<?php
/**
 * Home page.
 *
 * Every figure on this page is counted from the database rather than typed
 * into the markup. A landing page that claims "500 verified homes" when the
 * table holds four is the first thing a careful visitor checks, and the
 * first thing that costs you their trust.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$featured = [];
$stats = ['properties' => 0, 'cities' => 0, 'verified' => 0, 'cheapest' => null];

try {
    $featured = db()->query(
        "SELECT p.*, u.first_name AS landlord_name
         FROM properties p
         JOIN users u ON u.id = p.landlord_id
         WHERE p.status = 'published'
         ORDER BY p.instant_book DESC, p.rating DESC
         LIMIT 6"
    )->fetchAll();

    $stats = db()->query(
        "SELECT COUNT(*)                                        AS properties,
                COUNT(DISTINCT city)                            AS cities,
                SUM(verified_at IS NOT NULL)                    AS verified,
                MIN(monthly_rent)                               AS cheapest
         FROM properties
         WHERE status = 'published'"
    )->fetch() ?: $stats;
} catch (Throwable) {
    // The page still renders before database/install.php has been run.
    // A landing page that fatals because a table is missing is a bad first
    // impression on a machine that has only just cloned the project.
}

$pageTitle = 'Student accommodation, with your deposit protected';
$isHome    = true;

require dirname(__DIR__) . '/app/includes/header.php';
?>

<!-- ====================================================================
     HERO
     ==================================================================== -->
<section class="hero">
  <span class="hero__rule" aria-hidden="true"></span>
  <span class="hero__lines" aria-hidden="true"></span>

  <div class="wrap hero__inner">
    <p class="bts-eyebrow hero__eyebrow">Student accommodation, booked safely</p>

    <h1 class="bts-display">Pay the deposit.<br><span>Keep the leverage.</span></h1>

    <p class="hero__lede">
      Your deposit is held, not handed over. It only reaches the landlord once
      you have moved in and confirmed the place is what the advert said it was.
      If it isn&rsquo;t, you get your money back.
    </p>

    <dl class="hero__stats">
      <div>
        <dt class="bts-eyebrow">Homes listed</dt>
        <dd class="bts-display tnum"><?= number_format((int) $stats['properties']) ?></dd>
      </div>
      <div>
        <dt class="bts-eyebrow">Cities</dt>
        <dd class="bts-display tnum"><?= number_format((int) $stats['cities']) ?></dd>
      </div>
      <div>
        <dt class="bts-eyebrow">Booking fee</dt>
        <dd class="bts-display">None</dd>
      </div>
    </dl>
  </div>

  <div class="wrap">
    <form class="search-widget" action="<?= e(url('properties.php')) ?>" method="get">
      <div class="search-widget__grid">
        <div class="field">
          <label class="bts-eyebrow" for="hero-q">Where are you studying</label>
          <input id="hero-q" name="q" type="search" autocomplete="off"
                 placeholder="City, suburb or institution">
        </div>

        <div class="field">
          <label class="bts-eyebrow" for="hero-nsfas">Funding</label>
          <select id="hero-nsfas" name="nsfas">
            <option value="">Any</option>
            <option value="1">NSFAS accredited only</option>
          </select>
        </div>

        <div class="field">
          <div class="field__row">
            <label class="bts-eyebrow" for="hero-max">Monthly budget</label>
            <span class="field__value">up to <span id="heroMaxOut">R 6 000</span></span>
          </div>
          <input type="range" id="hero-max" name="max" min="2000" max="12000" step="250"
                 value="6000" data-money-out="heroMaxOut"
                 aria-label="Maximum monthly rent in rand">
        </div>

        <button type="submit" class="btn btn--primary">
          <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
          Find a home
        </button>
      </div>
    </form>
  </div>
  <div class="hero__spacer" aria-hidden="true"></div>
</section>

<!-- ====================================================================
     TRUST STRIP — counted, not claimed
     ==================================================================== -->
<section class="trust" aria-label="At a glance">
  <div class="wrap">
    <dl class="trust__grid">
      <div class="trust__item">
        <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><path d="M2 9V6a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v3M2 17h20M4 17v-6h16v6M6 11V9h5v2"/></svg>
        <div><dt class="bts-eyebrow">Homes listed</dt><dd class="bts-display tnum"><?= number_format((int) $stats['properties']) ?></dd></div>
      </div>
      <div class="trust__item">
        <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/></svg>
        <div><dt class="bts-eyebrow">Cities covered</dt><dd class="bts-display tnum"><?= number_format((int) $stats['cities']) ?></dd></div>
      </div>
      <div class="trust__item">
        <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
        <div><dt class="bts-eyebrow">Verified homes</dt><dd class="bts-display tnum"><?= number_format((int) $stats['verified']) ?></dd></div>
      </div>
      <div class="trust__item">
        <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><path d="M12 1v22M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        <div>
          <dt class="bts-eyebrow">From</dt>
          <dd class="bts-display tnum"><?= $stats['cheapest'] !== null ? e(money($stats['cheapest'])) : '&mdash;' ?></dd>
        </div>
      </div>
    </dl>
  </div>
</section>

<!-- ====================================================================
     HOW THE DEPOSIT IS PROTECTED — the thing that makes this different
     ==================================================================== -->
<section class="section section--sunken" id="how">
  <div class="wrap">
    <div class="section__head">
      <p class="bts-eyebrow section__eyebrow">How it works</p>
      <h2 class="bts-display section__title">Nobody holds your money but us, and we hold it badly on purpose.</h2>
      <p class="section__lede">
        The deposit sits where it is, doing nothing. That is the point. It is not
        working capital, it is not the landlord&rsquo;s, and it is not ours.
      </p>
    </div>

    <ol class="steps">
      <li class="reveal">
        <div class="step">
          <span class="bts-display step__n">01</span>
          <h3 class="bts-display step__t">Request the room</h3>
          <p class="step__b">
            Send a request with your move-in date. It costs nothing and commits
            you to nothing. The landlord has a deadline to answer, so a request
            cannot sit ignored while you wait and lose other options.
          </p>
        </div>
      </li>
      <li class="reveal">
        <div class="step" style="padding-left:4%">
          <span class="bts-display step__n">02</span>
          <h3 class="bts-display step__t">Pay the deposit</h3>
          <p class="step__b">
            Once the landlord accepts, you pay the deposit here. It is held, not
            forwarded. The landlord can see that it has been paid &mdash; which is
            what they actually need &mdash; without being able to touch it.
          </p>
        </div>
      </li>
      <li class="reveal">
        <div class="step" style="padding-left:8%">
          <span class="bts-display step__n">03</span>
          <h3 class="bts-display step__t">Move in, then release</h3>
          <p class="step__b">
            You confirm you have moved in and the place matches the listing. Only
            then does the money move. If it doesn&rsquo;t match, you raise it before
            releasing anything, and the deposit is still yours.
          </p>
        </div>
      </li>
    </ol>
  </div>
</section>

<!-- ====================================================================
     FEATURED LISTINGS
     ==================================================================== -->
<?php if ($featured): ?>
<section class="section">
  <div class="wrap">
    <div class="section__head">
      <p class="bts-eyebrow section__eyebrow">Available now</p>
      <h2 class="bts-display section__title">Rooms you can book today</h2>
    </div>

    <div class="listing-grid">
      <?php foreach ($featured as $property): ?>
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
              <?php if ($property['nsfas_accredited']): ?>
                <li class="chip">NSFAS accredited</li>
              <?php endif; ?>
              <?php if ($property['instant_book']): ?>
                <li class="chip">Instant book</li>
              <?php endif; ?>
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
  </div>
</section>
<?php else: ?>
<section class="section">
  <div class="wrap">
    <div class="empty-state">
      <h2 class="bts-display">No listings yet</h2>
      <p>Run <code>php database/install.php</code> to create the database and load the sample properties.</p>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ====================================================================
     LANDLORD CTA
     ==================================================================== -->
<section class="cta-band">
  <span class="cta-band__rule" aria-hidden="true"></span>
  <div class="wrap cta-band__inner">
    <div>
      <h2 class="bts-display">Letting to students?</h2>
      <p>
        Protection cuts both ways. A student who knows the deposit is safe is a
        student who commits &mdash; and you can see the money is there before
        anyone picks up a key.
      </p>
    </div>
    <a class="btn btn--primary" href="<?= e(url('register.php?role=landlord')) ?>" style="height:48px;padding-inline:28px">
      List a property
      <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
    </a>
  </div>
</section>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
