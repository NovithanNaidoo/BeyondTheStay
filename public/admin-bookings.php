<?php
/**
 * Admin — every booking on the platform.
 *
 * Filtering is done in SQL, not by fetching everything and filtering in
 * PHP. With four seeded bookings the difference is invisible; with four
 * thousand it is the difference between a page and a timeout, and the
 * habit is easier to keep than to retrofit.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';
require dirname(__DIR__) . '/app/includes/mailer.php';

$admin = require_auth('admin');

/* ── Status changes ───────────────────────────────────────────────────
   An admin override is a real power - it can move money. So each one is
   checked against what the booking currently is, rather than trusted
   from the form, and every change is written to the audit log with the
   status it came from.
   ─────────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $bookingId = filter_input(INPUT_POST, 'booking_id', FILTER_VALIDATE_INT);
    $newStatus = (string) ($_POST['new_status'] ?? '');

    $allowed = ['pending', 'approved', 'deposit_held', 'checked_in', 'completed', 'rejected', 'cancelled'];

    if (!$bookingId || !in_array($newStatus, $allowed, true)) {
        http_response_code(400);
        exit('Invalid request.');
    }

    $stmt = db()->prepare(
        'SELECT b.id, b.status, d.id AS deposit_id, d.status AS deposit_status
         FROM bookings b
         LEFT JOIN deposits d ON d.booking_id = b.id
         WHERE b.id = ?'
    );
    $stmt->execute([$bookingId]);
    $booking = $stmt->fetch();

    if (!$booking) {
        http_response_code(404);
        exit('Booking not found.');
    }

    /* Validated here, on the server, not by limiting the dropdown. The
       dropdown is a convenience; this is the rule. */
    $problem = booking_transition_error(
        (string) $booking['status'],
        $newStatus,
        $booking['deposit_status'] ?? null
    );

    if ($problem !== null) {
        flash('error', $problem);
        redirect('admin-bookings.php');
    }

    $pdo = db();
    $pdo->beginTransaction();

    $pdo->prepare('UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$newStatus, $bookingId]);

    /* Moving a booking to "deposit held" by hand is how an administrator
       records a payment that arrived outside the gateway - an EFT, say.
       The deposit row is updated to match, marked as a manual entry so
       it is never mistaken for a gateway payment during reconciliation. */
    if ($newStatus === 'deposit_held'
        && $booking['deposit_id']
        && $booking['deposit_status'] === 'not_paid') {

        $pdo->prepare(
            "UPDATE deposits
             SET status = 'held', paid_at = NOW(), gateway = 'manual',
                 gateway_status = 'recorded_by_admin',
                 reference_code = COALESCE(reference_code, ?)
             WHERE id = ?"
        )->execute(['MAN-' . strtoupper(bin2hex(random_bytes(4))), $booking['deposit_id']]);

        audit('admin.deposit_recorded_manually', 'booking', $bookingId, [
            'by' => (int) $admin['id'],
        ]);
    }

    /* Releasing on check-in, to match what the student is told. */
    if ($newStatus === 'checked_in'
        && $booking['deposit_id']
        && $booking['deposit_status'] === 'held') {

        $pdo->prepare("UPDATE deposits SET status = 'released', released_at = NOW() WHERE id = ?")
            ->execute([$booking['deposit_id']]);
    }

    $pdo->commit();

    audit('admin.booking_status_changed', 'booking', $bookingId, [
        'from' => $booking['status'],
        'to'   => $newStatus,
    ]);

    $emailed = false;
    if (mail_configured() && ($forEmail = booking_for_email($bookingId))) {
        $emailed = email_booking_status($forEmail, $newStatus, [], (int) $admin['id']);
    }

    flash('success', sprintf(
        'Booking #%d moved from %s to %s.%s',
        $bookingId,
        booking_status_label($booking['status']),
        booking_status_label($newStatus),
        mail_configured()
            ? ($emailed ? ' The student has been emailed.' : ' The email could not be sent.')
            : ' Email is off, so the student was not notified.'
    ));
    redirect('admin-bookings.php');
}

/* ── Filters ──────────────────────────────────────────────────────── */
$search       = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? '');

$where  = [];
$params = [];

if ($search !== '') {
    $where[] = '(CONCAT(u.first_name, " ", u.last_name) LIKE ?
                 OR u.email LIKE ?
                 OR u.student_number LIKE ?
                 OR p.title LIKE ?
                 OR d.reference_code LIKE ?)';
    $term = '%' . $search . '%';
    array_push($params, $term, $term, $term, $term, $term);
}

$validStatuses = ['pending', 'approved', 'deposit_held', 'checked_in', 'completed', 'rejected', 'cancelled'];
if (in_array($statusFilter, $validStatuses, true)) {
    $where[] = 'b.status = ?';
    $params[] = $statusFilter;
}

$sql = 'SELECT b.*,
               u.id   AS student_id,
               CONCAT(u.first_name, " ", u.last_name) AS student_name,
               u.email AS student_email,
               u.phone AS student_phone,
               u.student_number,
               p.title AS property_title,
               p.suburb, p.city,
               d.status AS deposit_status,
               d.reference_code,
               d.paid_at
        FROM bookings b
        JOIN users u      ON u.id = b.student_id
        JOIN properties p ON p.id = b.property_id
        LEFT JOIN deposits d ON d.booking_id = b.id';

if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}

/* Oldest pending first: the queue should surface what has been waiting
   longest, not what happens to have the highest id. */
$sql .= ' ORDER BY FIELD(b.status, "pending", "approved", "deposit_held", "checked_in", "completed", "rejected", "cancelled"),
                   b.created_at ASC';

$stmt = db()->prepare($sql);
$stmt->execute($params);
$bookings = $stmt->fetchAll();

// Counts for the filter tabs, unaffected by the current filter.
$counts = [];
foreach (db()->query('SELECT status, COUNT(*) AS n FROM bookings GROUP BY status')->fetchAll() as $row) {
    $counts[$row['status']] = (int) $row['n'];
}
$totalBookings = array_sum($counts);

$pageTitle = 'Bookings';
require dirname(__DIR__) . '/app/includes/header.php';
?>

<section class="section dashboard-head">
  <div>
    <p class="eyebrow">Administrator</p>
    <h1>Bookings</h1>
    <p>Every booking on the platform, oldest waiting first.</p>
  </div>
  <a class="button button-ghost" href="<?= e(url('admin.php')) ?>">Back to admin</a>
</section>

<section class="section report-section">
  <div class="panel">
    <form method="get" action="<?= e(url('admin-bookings.php')) ?>" class="booking-top">
      <div class="field" style="flex:1 1 320px">
        <label class="bts-eyebrow" for="q">Search</label>
        <input id="q" type="search" name="q" value="<?= e($search) ?>"
               placeholder="Student name, email, student number, property or payment reference">
      </div>

      <div class="field" style="flex:0 1 220px">
        <label class="bts-eyebrow" for="status">Status</label>
        <select id="status" name="status">
          <option value="">All statuses (<?= $totalBookings ?>)</option>
          <?php foreach ($validStatuses as $status): ?>
            <option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>>
              <?= e(booking_status_label($status)) ?> (<?= (int) ($counts[$status] ?? 0) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field" style="flex:0 0 auto; align-self:flex-end">
        <button class="button" type="submit">Filter</button>
      </div>
    </form>
  </div>

  <p class="results-count">
    <b><?= count($bookings) ?></b> booking<?= count($bookings) === 1 ? '' : 's' ?> shown
  </p>

  <?php if (!$bookings): ?>
    <div class="empty-state">
      <h3 class="bts-display">Nothing to show</h3>
      <p>
        <?= $search !== '' || $statusFilter !== ''
            ? 'No booking matches those filters.'
            : 'No bookings have been made yet.' ?>
      </p>
    </div>
  <?php else: ?>

    <?php foreach ($bookings as $booking): ?>
      <article class="booking-card">
        <div style="flex:1 1 420px">
          <span class="status status-<?= e($booking['status']) ?>">
            <?= e(booking_status_label($booking['status'])) ?>
          </span>

          <h3>
            <a class="stretch-link" href="<?= e(url('admin-booking.php?id=' . (int) $booking['id'])) ?>">
              #<?= (int) $booking['id'] ?> &middot; <?= e($booking['property_title']) ?>
            </a>
            <span style="font-weight:400">&mdash; <?= e($booking['suburb']) ?>, <?= e($booking['city']) ?></span>
          </h3>

          <p>
            <a href="<?= e(url('admin-student.php?id=' . (int) $booking['student_id'])) ?>">
              <?= e($booking['student_name']) ?>
            </a>
            &middot; <?= e($booking['student_email']) ?>
            &middot; <?= e($booking['student_phone']) ?>
            <?php if ($booking['student_number']): ?>
              &middot; student no. <?= e($booking['student_number']) ?>
            <?php endif; ?>
          </p>

          <p>
            Move-in <?= e(date('d M Y', strtotime((string) $booking['move_in_date']))) ?>
            &middot; requested <?= e(date('d M Y', strtotime((string) $booking['created_at']))) ?>
            &middot; rent <?= e(money($booking['monthly_rent'])) ?>
            &middot; deposit <?= e(money($booking['deposit_amount'])) ?>
          </p>

          <p>
            Deposit:
            <?php if ($booking['deposit_status'] === null): ?>
              <strong>no deposit record</strong>
            <?php else: ?>
              <strong><?= e(ucwords(str_replace('_', ' ', (string) $booking['deposit_status']))) ?></strong>
              <?php if ($booking['reference_code']): ?>
                &middot; ref <code><?= e($booking['reference_code']) ?></code>
              <?php endif; ?>
              <?php if ($booking['paid_at']): ?>
                &middot; paid <?= e(date('d M Y H:i', strtotime((string) $booking['paid_at']))) ?>
              <?php endif; ?>
            <?php endif; ?>
          </p>

          <?php if (!empty($booking['message'])): ?>
            <blockquote><?= e($booking['message']) ?></blockquote>
          <?php endif; ?>
        </div>

        <div style="flex:0 1 260px">
          <form method="post" class="form-row" style="margin-bottom:10px">
            <?= csrf_field() ?>
            <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">

            <label class="bts-eyebrow" for="status-<?= (int) $booking['id'] ?>">Change status</label>
            <select id="status-<?= (int) $booking['id'] ?>" name="new_status">
              <?php foreach ($validStatuses as $status): ?>
                <option value="<?= e($status) ?>" <?= $booking['status'] === $status ? 'selected' : '' ?>>
                  <?= e(booking_status_label($status)) ?>
                </option>
              <?php endforeach; ?>
            </select>

            <button class="button button-small" type="submit" style="margin-top:8px">Apply</button>
          </form>

          <a class="button button-small button-ghost button-block"
             href="<?= e(url('admin-booking.php?id=' . (int) $booking['id'])) ?>">
            Open &amp; send documents
          </a>
        </div>
      </article>
    <?php endforeach; ?>

  <?php endif; ?>
</section>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
