<?php
/**
 * A single property.
 *
 * The right-hand column (the "buybox") carries the money: rent, deposit,
 * and what actually happens to the deposit. That is the one thing a
 * student is nervous about, so it is stated on the page rather than left
 * to a terms link nobody opens.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    http_response_code(404);
    exit('Property not found.');
}

$stmt = db()->prepare(
    "SELECT p.*,
            CONCAT(u.first_name, ' ', u.last_name) AS landlord_name,
            u.verified_at AS landlord_verified
     FROM properties p
     JOIN users u ON u.id = p.landlord_id
     WHERE p.id = ? AND p.status = 'published'"
);
$stmt->execute([$id]);
$property = $stmt->fetch();

if (!$property) {
    http_response_code(404);
    exit('Property not found.');
}

// Gallery. Falls back to the cover image when no media rows exist yet.
$mediaStmt = db()->prepare(
    'SELECT media_url, caption, attribution, source_url
     FROM property_media
     WHERE property_id = ? AND media_type = "image"
     ORDER BY sort_order, id'
);
$mediaStmt->execute([$id]);
$media = $mediaStmt->fetchAll();

$amenities = json_decode((string) $property['amenities_json'], true) ?: [];
$user      = current_user();

$pageTitle = $property['title'];
$pageDesc  = 'Student accommodation in ' . $property['suburb'] . ', ' . $property['city']
           . ' from ' . money($property['monthly_rent']) . ' a month.';

require dirname(__DIR__) . '/app/includes/header.php';
?>

<div class="wrap detail">

  <div>
    <div class="detail__hero">
      <img src="<?= e(property_image($media[0]['media_url'] ?? $property['cover_image'])) ?>"
           alt="<?= e($property['title']) ?>" width="1280" height="720">
    </div>

    <div class="detail__head">
      <div>
        <h1 class="bts-display"><?= e($property['title']) ?></h1>
        <p class="detail__place">
          <?= e($property['suburb']) ?>, <?= e($property['city']) ?>, <?= e($property['province']) ?>
        </p>
      </div>

      <ul class="chips">
        <?php if ($property['verified_at'] !== null): ?>
          <li class="chip badge-inspected--static">Verified</li>
        <?php else: ?>
          <li class="chip badge-unconfirmed">Not yet verified</li>
        <?php endif; ?>
        <?php if ($property['nsfas_accredited']): ?><li class="chip">NSFAS accredited</li><?php endif; ?>
        <?php if ($property['instant_book']): ?><li class="chip">Instant book</li><?php endif; ?>
      </ul>
    </div>

    <p class="detail__blurb"><?= e($property['description']) ?></p>

    <?php if ($amenities): ?>
      <h2 class="bts-display" style="margin-top:40px">What&rsquo;s included</h2>
      <ul class="chips" style="margin-top:12px">
        <?php foreach ($amenities as $amenity): ?>
          <li class="chip chip--md"><?= e((string) $amenity) ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>

    <h2 class="bts-display" style="margin-top:40px">Managed by</h2>
    <p class="detail__place">
      <?= e($property['landlord_name']) ?> &mdash;
      <?= $property['landlord_verified'] ? 'identity verified' : 'verification pending' ?>
    </p>

    <?php
      /* The exact street address is withheld until a booking is approved.
         A full address on a public listing is how an empty property gets
         found by people who were not invited to it. */
    ?>
    <p class="note" style="margin-top:24px">
      The full street address is shared once a booking request is accepted.
    </p>

    <?php if (count($media) > 1): ?>
      <h2 class="bts-display" style="margin-top:40px">Photographs</h2>
      <div class="photo-grid">
        <?php foreach (array_slice($media, 1) as $shot): ?>
          <figure>
            <img src="<?= e(property_image($shot['media_url'])) ?>"
                 alt="<?= e($shot['caption'] ?? $property['title']) ?>"
                 loading="lazy" width="640" height="420">
            <?php if (!empty($shot['attribution'])): ?>
              <figcaption class="photo-credit">
                Photo:
                <?php if (!empty($shot['source_url'])): ?>
                  <a href="<?= e($shot['source_url']) ?>" rel="noopener"><?= e($shot['attribution']) ?></a>
                <?php else: ?>
                  <?= e($shot['attribution']) ?>
                <?php endif; ?>
              </figcaption>
            <?php endif; ?>
          </figure>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- ── Money, and what happens to it ─────────────────────────────── -->
  <aside>
    <div class="buybox">
      <p class="buybox__price">
        <b><?= e(money($property['monthly_rent'])) ?></b>
        <span>per month</span>
      </p>

      <p class="buybox__beds">
        <?= (int) $property['available_rooms'] ?>
        room<?= (int) $property['available_rooms'] === 1 ? '' : 's' ?> available
        &middot; near <?= e($property['near_institution']) ?>
      </p>

      <dl class="calc__lines" style="margin-top:20px">
        <div class="calc__pair">
          <dt>Deposit</dt>
          <dd class="tnum"><?= e(money($property['deposit_amount'])) ?></dd>
        </div>
        <div class="calc__pair">
          <dt>First month&rsquo;s rent</dt>
          <dd class="tnum"><?= e(money($property['monthly_rent'])) ?></dd>
        </div>
        <div class="calc__pair">
          <dt>Booking fee</dt>
          <dd class="tnum">None</dd>
        </div>
      </dl>

      <?php if ($property['available_rooms'] > 0): ?>
        <?php if ($user && ($user['role'] ?? '') === 'student'): ?>
          <a class="btn btn--primary btn--block" style="margin-top:20px"
             href="<?= e(url('book.php?property_id=' . (int) $property['id'])) ?>">
            <?= $property['instant_book'] ? 'Book instantly' : 'Request this room' ?>
          </a>
        <?php elseif ($user): ?>
          <p class="note" style="margin-top:20px">
            You are signed in as a <?= e($user['role']) ?>. Only student accounts can book.
          </p>
        <?php else: ?>
          <a class="btn btn--primary btn--block" style="margin-top:20px"
             href="<?= e(url('register.php')) ?>">Create an account to book</a>
          <p class="form-hint" style="margin-top:10px; text-align:center">
            Already have one? <a href="<?= e(url('login.php')) ?>">Sign in</a>.
          </p>
        <?php endif; ?>
      <?php else: ?>
        <p class="note" style="margin-top:20px">
          Fully booked. No rooms are available here at the moment.
        </p>
      <?php endif; ?>

      <p class="calc__disclaimer" style="margin-top:16px">
        Your deposit is held and released to the landlord only after you have
        moved in and confirmed the home matches this listing. In this
        demonstration build the gateway runs in test mode, so no real money
        moves at any point.
      </p>
    </div>
  </aside>

</div>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
