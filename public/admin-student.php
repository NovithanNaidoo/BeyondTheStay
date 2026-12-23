<?php
/**
 * Admin — one student's full record.
 *
 * ON PASSWORDS
 *
 * This page shows everything held about a student except their password,
 * and that is not an oversight or a feature left for later. Passwords are
 * stored as bcrypt hashes, which are one-way: there is nothing to display,
 * and nothing that could be displayed. If a student is locked out, the
 * answer is a reset link sent to their address - never an administrator
 * reading their password back to them, which would mean the system could
 * read it too.
 *
 * The hash is never selected from the database on this page. Not because
 * printing it would be catastrophic, but because a hash that is never
 * fetched cannot be leaked by a template mistake later.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$admin = require_auth('admin');

/* ── Document actions ──────────────────────────────────────────────
   Approve, reject, or delete. Deletion removes the stored file as well
   as the row - leaving the file behind would mean a student's identity
   document sitting on disk after the record saying it exists is gone,
   which is the worst of both worlds.

   Every action is audited, including what was deleted, because "the
   document is not there any more" needs an answer better than a shrug.
   ──────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action     = (string) ($_POST['action'] ?? '');
    $documentId = filter_input(INPUT_POST, 'document_id', FILTER_VALIDATE_INT);
    $backTo     = 'admin-student.php?id=' . (int) filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);

    if ($documentId && in_array($action, ['approve_document', 'reject_document', 'delete_document'], true)) {

        $lookup = db()->prepare('SELECT id, user_id, original_name, stored_name FROM user_documents WHERE id = ?');
        $lookup->execute([$documentId]);
        $document = $lookup->fetch();

        if (!$document) {
            flash('error', 'That document no longer exists.');

        } elseif ($action === 'delete_document') {
            $path = rtrim((string) config('uploads.directory'), '/\\')
                  . DIRECTORY_SEPARATOR . basename((string) $document['stored_name']);

            // The row goes whether or not the file does. A row pointing at
            // a file that is gone is worse than neither.
            if (is_file($path)) {
                @unlink($path);
            }

            db()->prepare('DELETE FROM user_documents WHERE id = ?')->execute([$documentId]);

            audit('admin.document_deleted', 'document', $documentId, [
                'user_id'       => (int) $document['user_id'],
                'original_name' => $document['original_name'],
            ]);
            flash('success', 'Document deleted.');

        } else {
            $status = $action === 'approve_document' ? 'approved' : 'rejected';
            db()->prepare('UPDATE user_documents SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?')
                ->execute([$status, (int) $admin['id'], $documentId]);

            audit('admin.document_' . $status, 'document', $documentId, [
                'user_id' => (int) $document['user_id'],
            ]);
            flash('success', 'Document ' . $status . '.');
        }
    }

    redirect($backTo);
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    http_response_code(400);
    exit('No student specified.');
}

/* Columns listed explicitly rather than SELECT * - that is what keeps
   password_hash out of $student in the first place. */
$stmt = db()->prepare(
    'SELECT id, role, first_name, last_name, email, phone, student_number,
            status, verified_at, created_at, updated_at
     FROM users WHERE id = ?'
);
$stmt->execute([$id]);
$student = $stmt->fetch();

if (!$student) {
    http_response_code(404);
    exit('No such user.');
}

// Bookings
$stmt = db()->prepare(
    'SELECT b.*, p.title AS property_title, p.suburb, p.city,
            d.status AS deposit_status, d.reference_code
     FROM bookings b
     JOIN properties p ON p.id = b.property_id
     LEFT JOIN deposits d ON d.booking_id = b.id
     WHERE b.student_id = ?
     ORDER BY b.created_at DESC'
);
$stmt->execute([$id]);
$bookings = $stmt->fetchAll();

// Documents
$stmt = db()->prepare(
    'SELECT id, document_type, original_name, mime_type, file_size, status, uploaded_at
     FROM user_documents WHERE user_id = ? ORDER BY uploaded_at DESC'
);
$stmt->execute([$id]);
$documents = $stmt->fetchAll();

// Support tickets. The table may not exist yet on an older database.
$tickets = [];
try {
    $stmt = db()->prepare(
        'SELECT id, reference, subject, category, status, priority, created_at
         FROM support_tickets WHERE raised_by = ? ORDER BY created_at DESC'
    );
    $stmt->execute([$id]);
    $tickets = $stmt->fetchAll();
} catch (PDOException) {
    $tickets = null; // distinguishes "table missing" from "none raised"
}

// Email history, same caveat.
$emails = [];
try {
    $stmt = db()->prepare(
        'SELECT id, template, subject, status, created_at, sent_at, attachment_name
         FROM sent_emails WHERE recipient_id = ? ORDER BY created_at DESC LIMIT 20'
    );
    $stmt->execute([$id]);
    $emails = $stmt->fetchAll();
} catch (PDOException) {
    $emails = null;
}

$pageTitle = $student['first_name'] . ' ' . $student['last_name'];
require dirname(__DIR__) . '/app/includes/header.php';
?>

<section class="section dashboard-head">
  <div>
    <p class="eyebrow"><?= e(ucfirst((string) $student['role'])) ?> record</p>
    <h1><?= e($student['first_name'] . ' ' . $student['last_name']) ?></h1>
    <p>Joined <?= e(date('d F Y', strtotime((string) $student['created_at']))) ?></p>
  </div>
  <a class="button button-ghost" href="<?= e(url('admin-bookings.php')) ?>">Back to bookings</a>
</section>

<section class="section dashboard-stack">
  <div class="dashboard-main">

    <h2>Bookings</h2>
    <?php if (!$bookings): ?>
      <div class="panel"><p>No bookings yet.</p></div>
    <?php else: ?>
      <?php foreach ($bookings as $booking): ?>
        <article class="booking-card">
          <div style="flex:1 1 320px">
            <span class="status status-<?= e($booking['status']) ?>">
              <?= e(booking_status_label($booking['status'])) ?>
            </span>
            <h3>#<?= (int) $booking['id'] ?> &middot; <?= e($booking['property_title']) ?></h3>
            <p><?= e($booking['suburb']) ?>, <?= e($booking['city']) ?></p>
            <p>
              Move-in <?= e(date('d M Y', strtotime((string) $booking['move_in_date']))) ?>
              &middot; rent <?= e(money($booking['monthly_rent'])) ?>
              &middot; deposit <?= e(money($booking['deposit_amount'])) ?>
            </p>
            <p>
              Deposit:
              <strong><?= e($booking['deposit_status']
                  ? ucwords(str_replace('_', ' ', (string) $booking['deposit_status']))
                  : 'no record') ?></strong>
              <?php if ($booking['reference_code']): ?>
                &middot; ref <code><?= e($booking['reference_code']) ?></code>
              <?php endif; ?>
            </p>
          </div>
          <a class="button button-small button-ghost"
             href="<?= e(url('admin-booking.php?id=' . (int) $booking['id'])) ?>">Open</a>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>

    <h2 style="margin-top:32px">Documents</h2>
    <div class="panel">
      <?php if (!$documents): ?>
        <p>Nothing uploaded.</p>
      <?php else: ?>
        <?php foreach ($documents as $document): ?>
          <div class="document-row">
            <div>
              <strong><?= e(ucwords(str_replace('_', ' ', (string) $document['document_type']))) ?></strong>
              <span>
                <a href="<?= e(url('document.php?id=' . (int) $document['id'])) ?>"
                   target="_blank" rel="noopener"><?= e($document['original_name']) ?></a>
                &middot; <?= e(number_format($document['file_size'] / 1024, 0)) ?> KB
                &middot; uploaded <?= e(date('d M Y', strtotime((string) $document['uploaded_at']))) ?>
              </span>
            </div>
            <div class="action-row">
              <span class="status status-<?= e($document['status'] === 'approved' ? 'completed' : $document['status']) ?>">
                <?= e(ucfirst((string) $document['status'])) ?>
              </span>

              <a class="button button-small button-ghost" target="_blank" rel="noopener"
                 href="<?= e(url('document.php?id=' . (int) $document['id'])) ?>">View</a>

              <?php if ($document['status'] !== 'approved'): ?>
                <form method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="user_id" value="<?= (int) $student['id'] ?>">
                  <input type="hidden" name="document_id" value="<?= (int) $document['id'] ?>">
                  <input type="hidden" name="action" value="approve_document">
                  <button class="button button-small" type="submit">Approve</button>
                </form>
              <?php endif; ?>

              <?php if ($document['status'] !== 'rejected'): ?>
                <form method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="user_id" value="<?= (int) $student['id'] ?>">
                  <input type="hidden" name="document_id" value="<?= (int) $document['id'] ?>">
                  <input type="hidden" name="action" value="reject_document">
                  <button class="button button-small button-ghost" type="submit">Reject</button>
                </form>
              <?php endif; ?>

              <form method="post"
                    onsubmit="return confirm('Delete this document permanently? The file is removed from disk and cannot be recovered.');">
                <?= csrf_field() ?>
                <input type="hidden" name="user_id" value="<?= (int) $student['id'] ?>">
                <input type="hidden" name="document_id" value="<?= (int) $document['id'] ?>">
                <input type="hidden" name="action" value="delete_document">
                <button class="button button-small button-danger" type="submit">Delete</button>
              </form>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <h2 style="margin-top:32px">Support tickets</h2>
    <div class="panel">
      <?php if ($tickets === null): ?>
        <p>The ticket tables are not in this database yet. Run
           <code>database/install.php</code> or the ticket migration.</p>
      <?php elseif (!$tickets): ?>
        <p>None raised.</p>
      <?php else: ?>
        <?php foreach ($tickets as $ticket): ?>
          <div class="admin-row">
            <div>
              <strong><?= e($ticket['reference']) ?> &middot; <?= e($ticket['subject']) ?></strong>
              <span>
                <?= e(ucwords(str_replace('_', ' ', (string) $ticket['category']))) ?>
                &middot; <?= e(ucfirst((string) $ticket['priority'])) ?> priority
                &middot; <?= e(date('d M Y', strtotime((string) $ticket['created_at']))) ?>
              </span>
            </div>
            <span class="status"><?= e(ucwords(str_replace('_', ' ', (string) $ticket['status']))) ?></span>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

  </div>

  <aside class="dashboard-side">

    <div class="panel">
      <h2>Account</h2>
      <dl class="booking-facts">
        <div><dt>Email</dt><dd><?= e($student['email']) ?></dd></div>
        <div><dt>Phone</dt><dd><?= e($student['phone']) ?></dd></div>
        <?php if ($student['student_number']): ?>
          <div><dt>Student number</dt><dd><?= e($student['student_number']) ?></dd></div>
        <?php endif; ?>
        <div><dt>Role</dt><dd><?= e(ucfirst((string) $student['role'])) ?></dd></div>
        <div>
          <dt>Status</dt>
          <dd>
            <span class="status status-<?= $student['status'] === 'active' ? 'completed' : 'rejected' ?>">
              <?= e(ucfirst((string) $student['status'])) ?>
            </span>
          </dd>
        </div>
        <div>
          <dt>Verified</dt>
          <dd><?= $student['verified_at']
                ? e(date('d M Y', strtotime((string) $student['verified_at'])))
                : 'Not verified' ?></dd>
        </div>
      </dl>
    </div>

    <div class="panel">
      <h2>Password</h2>
      <p style="color:var(--bts-ink-muted); font-size:.9rem">
        Not shown, and not retrievable. Passwords are stored as one-way
        hashes, so there is nothing here to display &mdash; the system
        cannot read them either. A locked-out student gets a reset link
        sent to their own address.
      </p>
    </div>

    <div class="panel">
      <h2>Email history</h2>
      <?php if ($emails === null): ?>
        <p style="font-size:.9rem">Not set up yet &mdash; run
           <code>database/migrate_add_invoices.php</code>.</p>
      <?php elseif (!$emails): ?>
        <p style="font-size:.9rem">Nothing sent to this address.</p>
      <?php else: ?>
        <?php foreach ($emails as $email): ?>
          <div class="admin-row">
            <div>
              <strong style="font-size:.9rem"><?= e($email['subject']) ?></strong>
              <span>
                <?= e(date('d M Y H:i', strtotime((string) $email['created_at']))) ?>
                <?php if ($email['attachment_name']): ?>
                  &middot; <?= e($email['attachment_name']) ?>
                <?php endif; ?>
              </span>
            </div>
            <span class="status status-<?= $email['status'] === 'sent' ? 'completed' : ($email['status'] === 'failed' ? 'rejected' : 'pending') ?>">
              <?= e(ucfirst((string) $email['status'])) ?>
            </span>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

  </aside>
</section>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
