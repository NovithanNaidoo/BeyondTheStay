<?php
/**
 * Student dashboard.
 *
 * Three questions a student arrives wanting answered, in this order:
 * where does my booking stand, what do I owe, and what does this place
 * know about me. The page is laid out to answer them in that order.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';
require dirname(__DIR__) . '/app/includes/payments.php';

$user = require_auth('student');

/* ── Actions ──────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'upload_nsfas') {
        $file = $_FILES['nsfas_document'] ?? null;

        if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
            flash('error', 'Select a valid document to upload.');

        } elseif ($file['size'] > (int) config('uploads.max_bytes')) {
            flash('error', 'The file exceeds the 5 MB limit.');

        } else {
            /* The MIME type is read from the file's own contents, not from
               the browser's claim about it. A .php renamed to .pdf announces
               itself as a PDF; finfo looks at the bytes. */
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);

            if (!in_array($mime, config('uploads.allowed_mime'), true)) {
                flash('error', 'Only PDF, JPG and PNG files are accepted.');
            } else {
                $extension = match ($mime) {
                    'application/pdf' => 'pdf',
                    'image/jpeg'      => 'jpg',
                    'image/png'       => 'png',
                };

                // Random name: the uploader never chooses where their file
                // lands or what it is called.
                $stored = bin2hex(random_bytes(20)) . '.' . $extension;
                $target = rtrim((string) config('uploads.directory'), DIRECTORY_SEPARATOR)
                        . DIRECTORY_SEPARATOR . $stored;

                if (move_uploaded_file($file['tmp_name'], $target)) {
                    db()->prepare(
                        'INSERT INTO user_documents
                            (user_id, document_type, original_name, stored_name,
                             mime_type, file_size, status, uploaded_at)
                         VALUES (?, "nsfas_proof", ?, ?, ?, ?, "pending", NOW())'
                    )->execute([$user['id'], basename($file['name']), $stored, $mime, $file['size']]);

                    audit('document.uploaded', 'user', (int) $user['id'], ['type' => 'nsfas_proof']);
                    flash('success', 'Document uploaded for administrator review.');
                } else {
                    flash('error', 'The file could not be saved.');
                }
            }
        }
        redirect('dashboard.php');
    }

    $bookingId = filter_input(INPUT_POST, 'booking_id', FILTER_VALIDATE_INT);

    if ($bookingId && in_array($action, ['simulate_deposit', 'confirm_checkin'], true)) {
        $stmt = db()->prepare(
            'SELECT b.*, d.id AS deposit_id, d.status AS deposit_status
             FROM bookings b
             JOIN deposits d ON d.booking_id = b.id
             WHERE b.id = ? AND b.student_id = ?'
        );
        $stmt->execute([$bookingId, $user['id']]);
        $booking = $stmt->fetch();

        if (!$booking) {
            http_response_code(404);
            exit('Booking not found.');
        }

        $pdo = db();

        if ($action === 'simulate_deposit'
            && $booking['status'] === 'approved'
            && $booking['deposit_status'] === 'not_paid') {

            $pdo->beginTransaction();
            $pdo->prepare('UPDATE bookings SET status = "deposit_held", updated_at = NOW() WHERE id = ?')
                ->execute([$bookingId]);
            $pdo->prepare(
                "UPDATE deposits SET status = 'held', paid_at = NOW(), reference_code = ? WHERE id = ?"
            )->execute(['SIM-' . strtoupper(bin2hex(random_bytes(4))), $booking['deposit_id']]);
            $pdo->commit();

            audit('deposit.simulated_hold', 'booking', $bookingId);
            flash('success', 'Deposit recorded as held. No real funds moved.');

        } elseif ($action === 'confirm_checkin'
            && $booking['status'] === 'deposit_held'
            && $booking['deposit_status'] === 'held') {

            $pdo->beginTransaction();
            $pdo->prepare('UPDATE bookings SET status = "checked_in", checked_in_at = NOW(), updated_at = NOW() WHERE id = ?')
                ->execute([$bookingId]);
            $pdo->prepare("UPDATE deposits SET status = 'released', released_at = NOW() WHERE id = ?")
                ->execute([$booking['deposit_id']]);
            $pdo->commit();

            audit('deposit.simulated_release', 'booking', $bookingId);
            flash('success', 'Check-in confirmed and the deposit released to the landlord.');
        } else {
            flash('error', 'That step is not available for this booking right now.');
        }

        redirect('dashboard.php');
    }
}

/* ── Data ─────────────────────────────────────────────────────────── */
$stmt = db()->prepare(
    'SELECT b.*, p.title, p.suburb, p.city, p.cover_image, p.near_institution,
            d.status AS deposit_status, d.reference_code
     FROM bookings b
     JOIN properties p ON p.id = b.property_id
     LEFT JOIN deposits d ON d.booking_id = b.id
     WHERE b.student_id = ?
     ORDER BY b.created_at DESC'
);
$stmt->execute([$user['id']]);
$bookings = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT id, document_type, original_name, status, uploaded_at
     FROM user_documents WHERE user_id = ? ORDER BY uploaded_at DESC'
);
$stmt->execute([$user['id']]);
$documents = $stmt->fetchAll();

// Invoices. The table may not exist on an older database.
$invoices = [];
try {
    $stmt = db()->prepare(
        'SELECT i.*, p.title AS property_title
         FROM invoices i
         JOIN bookings b   ON b.id = i.booking_id
         JOIN properties p ON p.id = b.property_id
         WHERE i.student_id = ?
         ORDER BY i.issued_at DESC'
    );
    $stmt->execute([$user['id']]);
    $invoices = $stmt->fetchAll();
} catch (PDOException) {
    $invoices = null;
}

/* ── At-a-glance figures ───────────────────────────────────────────
   Counted from the bookings already loaded rather than with four more
   round trips to the database. The set is small and already in memory;
   a query per tile would be work for nothing.
   ──────────────────────────────────────────────────────────────── */
$live = ['pending', 'approved', 'deposit_held', 'checked_in'];

$activeCount  = count(array_filter($bookings, fn ($b) => in_array($b['status'], $live, true)));
$heldTotal    = array_sum(array_map(
    fn ($b) => $b['deposit_status'] === 'held' ? (float) $b['deposit_amount'] : 0,
    $bookings
));
$awaitingPay  = array_filter($bookings, fn ($b) => $b['status'] === 'approved');

/* The soonest move-in still ahead of us. Past dates are excluded: a
   dashboard that says "next move-in: last March" is noise. */
$upcoming = array_filter(
    $bookings,
    fn ($b) => in_array($b['status'], ['approved', 'deposit_held', 'checked_in'], true)
            && strtotime((string) $b['move_in_date']) >= strtotime('today')
);
usort($upcoming, fn ($a, $b) => strtotime((string) $a['move_in_date']) <=> strtotime((string) $b['move_in_date']));
$nextMoveIn = $upcoming[0] ?? null;

$outstanding = 0.0;
foreach (($invoices ?: []) as $invoice) {
    if ($invoice['status'] === 'issued') {
        $outstanding += (float) $invoice['total_amount'];
    }
}

/* ── The single next thing to do ───────────────────────────────────
   One action, not a list. A dashboard that offers six equally weighted
   options has not actually helped anyone decide anything.
   ──────────────────────────────────────────────────────────────── */
$nextStep = null;

/* reset() takes its argument by reference, so the array has to be a
   variable - reset(array_filter(...)) raises a notice on every load.
   array_filter preserves keys too, so [0] is not safe here. */
$payNow = $awaitingPay ? reset($awaitingPay) : null;

$heldBookings = array_filter($bookings, fn ($b) => $b['status'] === 'deposit_held');
$checkIn      = $heldBookings ? reset($heldBookings) : null;

if ($payNow) {
    $nextStep = [
        'title'  => 'Pay your deposit to secure ' . $payNow['title'],
        'body'   => 'The landlord has accepted your request. The room stays listed, and another student can still book it, until the deposit is paid.',
        'label'  => 'Pay ' . money($payNow['deposit_amount']),
        'anchor' => payments_configured()
            ? url('pay.php?booking_id=' . (int) $payNow['id'])
            : '#bookings',
        'tone'   => 'urgent',
    ];
} elseif ($checkIn) {
    $nextStep = [
        'title'  => 'Confirm your check-in at ' . $checkIn['title'],
        'body'   => 'Once you have moved in and checked the place matches its listing, confirm here. That releases your deposit to the landlord.',
        'label'  => 'Review the booking',
        'anchor' => '#bookings',
        'tone'   => 'normal',
    ];
} elseif (!$documents) {
    $nextStep = [
        'title'  => 'Upload your supporting documents',
        'body'   => 'NSFAS proof or proof of registration lets a landlord accept your request faster, because they can see you are a registered student.',
        'label'  => 'Upload now',
        'anchor' => '#profile',
        'tone'   => 'normal',
    ];
} elseif (!$bookings) {
    $nextStep = [
        'title'  => 'Find somewhere to stay',
        'body'   => 'Filter by city, budget and NSFAS accreditation. Requesting a room costs nothing and commits you to nothing.',
        'label'  => 'Browse homes',
        'anchor' => url('properties.php'),
        'tone'   => 'normal',
    ];
}

/* ── Suggestions ───────────────────────────────────────────────────
   Homes in the city the student is already looking at, since that is
   the strongest signal available. Anything they have already booked is
   excluded - suggesting the room you are living in is not a suggestion.
   ──────────────────────────────────────────────────────────────── */
$suggestCity = $bookings[0]['city'] ?? null;
$bookedIds   = array_map(fn ($b) => (int) $b['property_id'], $bookings) ?: [0];
$placeholders = implode(',', array_fill(0, count($bookedIds), '?'));

if ($suggestCity) {
    $sql = "SELECT * FROM properties
            WHERE status = 'published' AND city = ?
              AND available_rooms > 0
              AND id NOT IN ($placeholders)
            ORDER BY rating DESC LIMIT 3";
    $params = array_merge([$suggestCity], $bookedIds);
} else {
    $sql = "SELECT * FROM properties
            WHERE status = 'published' AND available_rooms > 0
            ORDER BY created_at DESC, rating DESC LIMIT 3";
    $params = [];
}

$stmt = db()->prepare($sql);
$stmt->execute($params);
$suggestions = $stmt->fetchAll();

$pageTitle = 'Your dashboard';
require dirname(__DIR__) . '/app/includes/header.php';
?>

<section class="section dashboard-head">
  <div>
    <p class="eyebrow">Student dashboard</p>
    <h1>Hi, <?= e($user['first_name']) ?>.</h1>
    <p>Everything about your bookings, payments and account in one place.</p>
  </div>
  <a class="button" href="<?= e(url('properties.php')) ?>">Find another home</a>
</section>

<!-- ── AT A GLANCE ──────────────────────────────────────────────── -->
<section class="section metric-row">
  <article>
    <span>Active bookings</span>
    <strong><?= (int) $activeCount ?></strong>
  </article>
  <article>
    <span>Deposit held for you</span>
    <strong><?= e(money($heldTotal)) ?></strong>
  </article>
  <article>
    <span>Outstanding</span>
    <strong><?= e(money($outstanding)) ?></strong>
  </article>
  <article>
    <span>Next move-in</span>
    <strong><?= $nextMoveIn
        ? e(date('j M', strtotime((string) $nextMoveIn['move_in_date'])))
        : '&mdash;' ?></strong>
  </article>
</section>

<!-- ── THE NEXT THING TO DO ─────────────────────────────────────── -->
<?php if ($nextStep): ?>
<section class="section report-section">
  <div class="next-step next-step--<?= e($nextStep['tone']) ?>">
    <div>
      <p class="bts-eyebrow">Your next step</p>
      <h2 class="bts-display"><?= e($nextStep['title']) ?></h2>
      <p><?= e($nextStep['body']) ?></p>
    </div>
    <a class="button" href="<?= e($nextStep['anchor']) ?>"><?= e($nextStep['label']) ?></a>
  </div>
</section>
<?php endif; ?>

<!-- ── BOOKINGS ─────────────────────────────────────────────────── -->
<section class="section report-section" id="bookings">
  <h2 class="bts-display">Your bookings</h2>

  <?php if (!$bookings): ?>
    <div class="empty-state">
      <h3 class="bts-display">No bookings yet</h3>
      <p>When you request a room it appears here, and you can follow it all the way to check-in.</p>
      <p><a class="button" href="<?= e(url('properties.php')) ?>">Browse homes</a></p>
    </div>
  <?php else: ?>

    <?php foreach ($bookings as $booking): ?>
      <article class="booking-card">
        <div style="flex:1 1 380px">
          <span class="status status-<?= e($booking['status']) ?>">
            <?= e(booking_status_label($booking['status'])) ?>
          </span>

          <h3><?= e($booking['title']) ?></h3>
          <p><?= e($booking['suburb']) ?>, <?= e($booking['city']) ?> &middot; near <?= e($booking['near_institution']) ?></p>
          <p>
            Move-in <?= e(date('d M Y', strtotime((string) $booking['move_in_date']))) ?>
            &middot; rent <?= e(money($booking['monthly_rent'])) ?>
            &middot; deposit <?= e(money($booking['deposit_amount'])) ?>
          </p>

          <?php
            /* Say plainly where this stands. "Pending" on its own tells a
               student nothing about whether they need to do something. */
            /* The message is derived from the booking status AND the
               deposit, never from the status alone. A booking forced to
               "checked in" by an administrator while its deposit was
               never paid used to tell the student their money had been
               released to the landlord - money they had not paid. A
               sentence about someone's deposit has to be true. */
            $paid = in_array((string) $booking['deposit_status'], ['held', 'released'], true);

            [$meaning, $tone] = match (true) {
                $booking['status'] === 'pending'
                    => ['Waiting for the landlord to respond. Nothing for you to do yet.', 'deadline'],

                $booking['status'] === 'approved'
                    => ['Approved. The room is not held until the deposit is paid.', 'success-line'],

                $booking['status'] === 'deposit_held' && $paid
                    => ['Your deposit is held safely. Confirm check-in once you have moved in and checked the place over.', 'success-line'],

                $booking['status'] === 'deposit_held'
                    => ['Marked as secured, but no deposit payment is recorded against it. Please contact support before moving in.', 'deadline'],

                $booking['status'] === 'checked_in' && $booking['deposit_status'] === 'released'
                    => ['Checked in. Your deposit has been released to the landlord.', 'success-line'],

                $booking['status'] === 'checked_in' && $paid
                    => ['Checked in. Your deposit is still held.', 'success-line'],

                $booking['status'] === 'checked_in'
                    => ['Marked as checked in. No deposit was paid for this booking, so nothing has been released.', 'deadline'],

                $booking['status'] === 'completed' && $paid
                    => ['Completed.', 'success-line'],

                $booking['status'] === 'completed'
                    => ['Marked as completed. No deposit payment is recorded against it.', 'deadline'],

                $booking['status'] === 'rejected'
                    => ['The landlord declined this request. Nothing was charged.', 'deadline'],

                $booking['status'] === 'cancelled' && $paid
                    => ['Cancelled. Your deposit will be refunded.', 'deadline'],

                $booking['status'] === 'cancelled'
                    => ['Cancelled. Nothing was charged.', 'deadline'],

                default => ['', ''],
            };
          ?>
          <?php if ($meaning !== ''): ?>
            <p class="<?= e($tone) ?>"><?= e($meaning) ?></p>
          <?php endif; ?>

          <?php if ($booking['reference_code']): ?>
            <p class="deadline">Payment reference <code><?= e($booking['reference_code']) ?></code></p>
          <?php endif; ?>
        </div>

        <div style="flex:0 1 240px">
          <?php if ($booking['status'] === 'approved'): ?>
            <?php if (payments_configured()): ?>
              <a class="button button-block"
                 href="<?= e(url('pay.php?booking_id=' . (int) $booking['id'])) ?>">
                Pay <?= e(money($booking['deposit_amount'])) ?>
              </a>
              <p class="deadline" style="margin-top:8px">
                <?= payments_in_test_mode()
                    ? 'Test mode &mdash; use a Paystack test card. No real money moves.'
                    : 'Secure payment via Paystack.' ?>
              </p>
            <?php else: ?>
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                <input type="hidden" name="action" value="simulate_deposit">
                <button class="button button-block" type="submit">Pay the deposit</button>
              </form>
              <p class="deadline" style="margin-top:8px">Simulated &mdash; no gateway is configured.</p>
            <?php endif; ?>

          <?php elseif ($booking['status'] === 'deposit_held'): ?>
            <form method="post"
                  onsubmit="return confirm('Only confirm once you have moved in and checked the place matches the listing. This releases your deposit to the landlord.');">
              <?= csrf_field() ?>
              <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
              <input type="hidden" name="action" value="confirm_checkin">
              <button class="button button-block" type="submit">Confirm check-in</button>
            </form>
            <p class="deadline" style="margin-top:8px">This releases your deposit. Check the place first.</p>
          <?php endif; ?>

          <a class="button button-small button-ghost button-block" style="margin-top:10px"
             href="<?= e(url('property.php?id=' . (int) $booking['property_id'])) ?>">View the listing</a>
        </div>
      </article>
    <?php endforeach; ?>

  <?php endif; ?>
</section>

<!-- ── INVOICES ─────────────────────────────────────────────────── -->
<?php if ($invoices !== null): ?>
<section class="section report-section">
  <h2 class="bts-display">Invoices and payments</h2>

  <?php if (!$invoices): ?>
    <div class="panel">
      <p>No invoices yet. One is issued once a landlord accepts a booking.</p>
    </div>
  <?php else: ?>
    <div class="report-table-wrap">
      <table class="report-table">
        <thead>
          <tr>
            <th>Invoice</th><th>Property</th><th>Issued</th>
            <th>Deposit</th><th>Rent</th><th>Total</th><th>Status</th><th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($invoices as $invoice): ?>
            <tr>
              <td><strong><?= e($invoice['invoice_number']) ?></strong></td>
              <td><?= e($invoice['property_title']) ?></td>
              <td><?= e(date('d M Y', strtotime((string) $invoice['issued_at']))) ?></td>
              <td><?= e(money($invoice['deposit_amount'])) ?></td>
              <td><?= e(money($invoice['rent_amount'])) ?></td>
              <td><strong><?= e(money($invoice['total_amount'])) ?></strong></td>
              <td>
                <span class="status status-<?= $invoice['status'] === 'paid' ? 'completed' : ($invoice['status'] === 'void' ? 'rejected' : 'pending') ?>">
                  <?= e(ucfirst((string) $invoice['status'])) ?>
                </span>
              </td>
              <td>
                <a class="button button-small button-ghost" target="_blank" rel="noopener"
                   href="<?= e(url('invoice.php?id=' . (int) $invoice['id'])) ?>">View</a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<!-- ── SUGGESTIONS ──────────────────────────────────────────────── -->
<?php if ($suggestions): ?>
<section class="section report-section">
  <div class="report-section-head">
    <h2 class="bts-display">
      <?= $suggestCity ? 'More homes in ' . e($suggestCity) : 'Recently listed' ?>
    </h2>
    <a href="<?= e(url('properties.php' . ($suggestCity ? '?q=' . urlencode($suggestCity) : ''))) ?>">See all</a>
  </div>

  <div class="listing-grid" style="margin-top:16px">
    <?php foreach ($suggestions as $suggestion): ?>
      <article class="listing-card">
        <div class="listing-card__media">
          <img src="<?= e(property_image($suggestion['cover_image'])) ?>"
               alt="<?= e($suggestion['title']) ?>" loading="lazy" width="640" height="420">
          <?php if ($suggestion['verified_at'] !== null): ?>
            <span class="badge-inspected">Verified</span>
          <?php endif; ?>
        </div>
        <div class="listing-card__body">
          <div class="listing-card__head">
            <h3 class="bts-display listing-card__name">
              <a href="<?= e(url('property.php?id=' . (int) $suggestion['id'])) ?>"><?= e($suggestion['title']) ?></a>
            </h3>
            <p class="listing-card__price">
              <b><?= e(money($suggestion['monthly_rent'])) ?></b><span>per month</span>
            </p>
          </div>
          <p class="listing-card__meta"><?= e($suggestion['suburb']) ?> &middot; <?= e($suggestion['city']) ?></p>
          <ul class="chips">
            <?php if ($suggestion['nsfas_accredited']): ?><li class="chip">NSFAS</li><?php endif; ?>
            <?php if ($suggestion['instant_book']): ?><li class="chip">Instant book</li><?php endif; ?>
          </ul>
        </div>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<!-- ── PROFILE AND DOCUMENTS ────────────────────────────────────── -->
<section class="section dashboard-stack" id="profile">
  <div class="dashboard-side">

    <div class="panel">
      <h2>Your details</h2>
      <dl class="booking-facts">
        <div><dt>Name</dt><dd><?= e($user['first_name'] . ' ' . $user['last_name']) ?></dd></div>
        <div><dt>Email</dt><dd><?= e($user['email']) ?></dd></div>
        <div><dt>Phone</dt><dd><?= e($user['phone']) ?></dd></div>
        <?php if (!empty($user['student_number'])): ?>
          <div><dt>Student number</dt><dd><?= e($user['student_number']) ?></dd></div>
        <?php endif; ?>
        <div>
          <dt>Member since</dt>
          <dd><?= e(date('M Y', strtotime((string) $user['created_at']))) ?></dd>
        </div>
        <div>
          <dt>Verified</dt>
          <dd><?= !empty($user['verified_at'])
                ? e(date('d M Y', strtotime((string) $user['verified_at'])))
                : 'Not yet' ?></dd>
        </div>
      </dl>
      <p class="deadline" style="margin-top:12px">
        To change any of these, raise it with support &mdash; editing your own
        details is not available yet.
      </p>
    </div>

    <div class="panel">
      <h2>Your documents</h2>
      <p style="font-size:.9rem;color:var(--bts-ink-muted);margin-bottom:12px">
        NSFAS proof or other evidence, for administrator review. Use demo
        files only &mdash; this is not a live service.
      </p>

      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload_nsfas">
        <div class="form-row">
          <label for="nsfas-document">PDF, JPG or PNG, up to 5 MB</label>
          <input id="nsfas-document" type="file" name="nsfas_document"
                 accept=".pdf,.jpg,.jpeg,.png" required>
        </div>
        <button class="button button-block" type="submit">Upload</button>
      </form>

      <?php if ($documents): ?>
        <div style="margin-top:16px">
          <?php foreach ($documents as $document): ?>
            <div class="document-row">
              <div>
                <a href="<?= e(url('document.php?id=' . (int) $document['id'])) ?>"
                   target="_blank" rel="noopener"><?= e($document['original_name']) ?></a>
                <span><?= e(date('d M Y', strtotime((string) $document['uploaded_at']))) ?></span>
              </div>
              <span class="status status-<?= e($document['status'] === 'approved' ? 'completed' : $document['status']) ?>">
                <?= e(ucfirst((string) $document['status'])) ?>
              </span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="panel dark">
      <h2>Staying safe</h2>
      <p>
        Never pay a landlord outside this process. If someone asks you to
        transfer a deposit directly, to pay before a viewing, or to use a
        different account &mdash; stop, and report it.
      </p>
    </div>

  </div>
</section>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
