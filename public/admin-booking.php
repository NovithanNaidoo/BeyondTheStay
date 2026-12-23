<?php
/**
 * Admin — one booking, in full, with the documents that go with it.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';
require dirname(__DIR__) . '/app/includes/invoices.php';
require dirname(__DIR__) . '/app/includes/mailer.php';

$admin = require_auth('admin');

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT)
   ?: filter_input(INPUT_POST, 'booking_id', FILTER_VALIDATE_INT);

if (!$id) {
    http_response_code(400);
    exit('No booking specified.');
}

/** Is outgoing mail configured? Checked rather than assumed. */
$mailerReady = mail_configured();

/* ── Actions ──────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'issue_invoice') {
        try {
            $invoiceId = issue_invoice($id, (int) $admin['id']);
            flash('success', 'Invoice issued.');
        } catch (Throwable $e) {
            flash('error', 'Could not issue the invoice: ' . $e->getMessage());
        }

    } elseif ($action === 'send_confirmation') {
        if (!$mailerReady) {
            flash('error', 'Email is not configured, so nothing was sent.');
        } else {
            $forEmail = booking_for_email($id);

            /* Attach the live invoice, if there is one. The attachment is
               the invoice page fetched as HTML rather than a PDF: Dompdf
               is not installed, and an HTML attachment a student can open
               is more use than no attachment at all. When Dompdf arrives,
               only these few lines change. */
            $attachments = [];
            $invoiceId = null;

            /* The display queries lower down guard against the invoices
               table not existing yet, but this one did not - so pressing
               Send on a database that had not been migrated took the whole
               page down with an uncaught PDOException. A missing invoice is
               a reason to send the email without an attachment, never a
               reason to lose the page. */
            try {
                $live = db()->prepare("SELECT id, invoice_number FROM invoices WHERE booking_id = ? AND status <> 'void' LIMIT 1");
                $live->execute([$id]);

                if ($row = $live->fetch()) {
                    $invoiceId = (int) $row['id'];
                    if ($rendered = render_invoice_html($invoiceId)) {
                        $attachments[] = [
                            'name'    => $row['invoice_number'] . '.html',
                            'content' => $rendered,
                            'type'    => 'text/html; charset=UTF-8',
                        ];
                    }
                }
            } catch (PDOException) {
                // No invoices table yet. Send the confirmation anyway.
            }

            if (!$forEmail) {
                flash('error', 'Could not load the booking.');
            } else {
                $ok = email_booking_status(
                    $forEmail,
                    (string) $forEmail['status'],
                    $attachments,
                    (int) $admin['id']
                );

                if ($ok) {
                    /* Naming the student's address alone is misleading on a
                       sandbox host: the message is addressed to them but
                       intercepted, so "Sent to <student>" sends people to
                       check an inbox nothing will ever arrive in. */
                    $sandbox = str_contains((string) config('mail.host', ''), 'sandbox');

                    flash('success',
                        'Email sent' . ($attachments ? ' with the invoice attached' : '') . '. '
                        . ($sandbox
                            ? 'It was addressed to ' . $forEmail['student_email']
                              . ' but captured by your Mailtrap sandbox - open mailtrap.io to read it. '
                              . 'Nothing was delivered to a real inbox.'
                            : 'Delivered to ' . $forEmail['student_email'] . '.'));
                } else {
                    flash('error', 'The send failed. The reason is in the email history below.');
                }
            }
        }

    } elseif ($action === 'delete_message') {
        /* The message is cleared, not the booking. And the fact that it
           was cleared is written to the audit log along with the text,
           because an administrator quietly removing what a student wrote
           is exactly the kind of thing that needs to leave a trace. */
        $previous = db()->prepare('SELECT message FROM bookings WHERE id = ?');
        $previous->execute([$id]);
        $text = (string) $previous->fetchColumn();

        db()->prepare('UPDATE bookings SET message = NULL, updated_at = NOW() WHERE id = ?')
            ->execute([$id]);

        audit('admin.booking_message_deleted', 'booking', $id, ['removed_text' => $text]);
        flash('success', 'Message removed. The original is kept in the audit log.');

    } elseif ($action === 'void_invoice') {
        $invoiceId = filter_input(INPUT_POST, 'invoice_id', FILTER_VALIDATE_INT);
        if ($invoiceId) {
            db()->prepare("UPDATE invoices SET status = 'void', voided_at = NOW() WHERE id = ?")
                ->execute([$invoiceId]);
            audit('invoice.voided', 'invoice', $invoiceId, ['booking_id' => $id]);
            flash('success', 'Invoice voided. It keeps its number and stays on the record.');
        }
    }

    redirect('admin-booking.php?id=' . $id);
}

/* ── The booking ──────────────────────────────────────────────────── */
$stmt = db()->prepare(
    'SELECT b.*,
            u.id AS student_id,
            CONCAT(u.first_name, " ", u.last_name) AS student_name,
            u.email AS student_email, u.phone AS student_phone, u.student_number,
            p.title AS property_title, p.address_line, p.suburb, p.city, p.province,
            CONCAT(l.first_name, " ", l.last_name) AS landlord_name,
            l.email AS landlord_email,
            d.status AS deposit_status, d.reference_code, d.paid_at, d.released_at
     FROM bookings b
     JOIN users u      ON u.id = b.student_id
     JOIN properties p ON p.id = b.property_id
     JOIN users l      ON l.id = p.landlord_id
     LEFT JOIN deposits d ON d.booking_id = b.id
     WHERE b.id = ?'
);
$stmt->execute([$id]);
$booking = $stmt->fetch();

if (!$booking) {
    http_response_code(404);
    exit('Booking not found.');
}

// Invoices for this booking
$invoices = [];
try {
    $stmt = db()->prepare('SELECT * FROM invoices WHERE booking_id = ? ORDER BY issued_at DESC');
    $stmt->execute([$id]);
    $invoices = $stmt->fetchAll();
} catch (PDOException) {
    $invoices = null; // table not migrated yet
}

// Emails about this booking
$emails = [];
try {
    $stmt = db()->prepare(
        'SELECT id, template, subject, status, created_at, sent_at, attachment_name, error_message
         FROM sent_emails WHERE booking_id = ? ORDER BY created_at DESC'
    );
    $stmt->execute([$id]);
    $emails = $stmt->fetchAll();
} catch (PDOException) {
    $emails = null;
}

$activeInvoice = null;
foreach (($invoices ?: []) as $invoice) {
    if ($invoice['status'] !== 'void') { $activeInvoice = $invoice; break; }
}

$pageTitle = 'Booking #' . (int) $booking['id'];
require dirname(__DIR__) . '/app/includes/header.php';
?>

<section class="section dashboard-head">
  <div>
    <p class="eyebrow">Booking #<?= (int) $booking['id'] ?></p>
    <h1><?= e($booking['property_title']) ?></h1>
    <p>
      <?= e($booking['suburb']) ?>, <?= e($booking['city']) ?>
      &middot; requested <?= e(date('d F Y', strtotime((string) $booking['created_at']))) ?>
    </p>
  </div>
  <a class="button button-ghost" href="<?= e(url('admin-bookings.php')) ?>">Back to bookings</a>
</section>

<section class="section dashboard-stack dashboard-stack--summary-first">
  <div class="dashboard-main">

    <?php if ($invoices !== null): ?>
    <h2>Documents</h2>

      <?php if (!$activeInvoice): ?>
        <div class="panel">
          <p style="margin-bottom:16px">
            No invoice has been issued for this booking. Issuing one records
            the deposit and first month&rsquo;s rent as they stand today, and
            gives it a number that is never reused.
          </p>
          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
            <input type="hidden" name="action" value="issue_invoice">
            <button class="button" type="submit">Issue invoice</button>
          </form>
        </div>
      <?php endif; ?>

      <?php foreach ($invoices as $invoice): ?>
        <article class="booking-card">
          <div style="flex:1 1 320px">
            <span class="status status-<?= $invoice['status'] === 'void' ? 'rejected' : ($invoice['status'] === 'paid' ? 'completed' : 'pending') ?>">
              <?= e(ucfirst((string) $invoice['status'])) ?>
            </span>
            <h3><?= e($invoice['invoice_number']) ?></h3>
            <p>
              Issued <?= e(date('d M Y', strtotime((string) $invoice['issued_at']))) ?>
              to <?= e($invoice['billed_to_name']) ?> &lt;<?= e($invoice['billed_to_email']) ?>&gt;
            </p>
            <p>
              Deposit <?= e(money($invoice['deposit_amount'])) ?>
              &middot; rent <?= e(money($invoice['rent_amount'])) ?>
              &middot; <strong>total <?= e(money($invoice['total_amount'])) ?></strong>
            </p>
          </div>

          <div class="action-row">
            <a class="button button-small button-ghost" target="_blank"
               href="<?= e(url('invoice.php?id=' . (int) $invoice['id'])) ?>">View</a>

            <?php if ($invoice['status'] !== 'void'): ?>
              <form method="post" onsubmit="return confirm('Void <?= e($invoice['invoice_number']) ?>? It keeps its number and stays on the record.');">
                <?= csrf_field() ?>
                <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
                <input type="hidden" name="invoice_id" value="<?= (int) $invoice['id'] ?>">
                <input type="hidden" name="action" value="void_invoice">
                <button class="button button-small button-danger" type="submit">Void</button>
              </form>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>

    <?php endif; ?>

    <h2 style="margin-top:32px">Send to student</h2>
    <div class="panel">
      <?php if (!$mailerReady): ?>
        <div class="notice-box">
          <strong>Email is not set up yet.</strong>
          <span>
            No SMTP host or username is set in <code>config.php</code>. Add
            your Mailtrap details to the <code>mail</code> block and this
            button turns on. It is disabled rather than failing silently
            &mdash; mail that disappears without an error is worse than
            mail that refuses.
          </span>
        </div>
      <?php endif; ?>

      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
        <input type="hidden" name="action" value="send_confirmation">
        <p style="margin-bottom:12px">
          Sends a booking confirmation to <strong><?= e($booking['student_email']) ?></strong><?php
            if ($activeInvoice): ?>, with <?= e($activeInvoice['invoice_number']) ?> attached<?php
            endif; ?>.
        </p>
        <button class="button" type="submit" <?= $mailerReady ? '' : 'disabled' ?>>
          Send confirmation<?= $activeInvoice ? ' and invoice' : '' ?>
        </button>
      </form>
    </div>

    <?php if ($emails !== null): ?>
    <h2 style="margin-top:32px">Email history</h2>
    <div class="panel">
      <?php if (!$emails): ?>
        <p>Nothing has been sent about this booking.</p>
      <?php else: ?>
        <?php foreach ($emails as $email): ?>
          <div class="admin-row">
            <div>
              <strong><?= e($email['subject']) ?></strong>
              <span>
                <?= e(date('d M Y H:i', strtotime((string) $email['created_at']))) ?>
                <?php if ($email['attachment_name']): ?> &middot; <?= e($email['attachment_name']) ?><?php endif; ?>
                <?php if ($email['error_message']): ?> &middot; <?= e($email['error_message']) ?><?php endif; ?>
              </span>
            </div>
            <span class="status status-<?= $email['status'] === 'sent' ? 'completed' : ($email['status'] === 'failed' ? 'rejected' : 'pending') ?>">
              <?= e(ucfirst((string) $email['status'])) ?>
            </span>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  </div>

  <aside class="dashboard-side">

    <div class="panel">
      <h2>Status</h2>
      <p>
        <span class="status status-<?= e($booking['status']) ?>">
          <?= e(booking_status_label($booking['status'])) ?>
        </span>
      </p>
      <dl class="booking-facts" style="margin-top:16px">
        <div><dt>Move-in</dt><dd><?= e(date('d M Y', strtotime((string) $booking['move_in_date']))) ?></dd></div>
        <div><dt>Monthly rent</dt><dd><?= e(money($booking['monthly_rent'])) ?></dd></div>
        <div><dt>Deposit</dt><dd><?= e(money($booking['deposit_amount'])) ?></dd></div>
        <div>
          <dt>Deposit state</dt>
          <dd><?= e($booking['deposit_status']
                ? ucwords(str_replace('_', ' ', (string) $booking['deposit_status']))
                : 'no record') ?></dd>
        </div>
        <?php if ($booking['reference_code']): ?>
          <div><dt>Payment ref</dt><dd><code><?= e($booking['reference_code']) ?></code></dd></div>
        <?php endif; ?>
      </dl>
    </div>

    <div class="panel">
      <h2>Student</h2>
      <dl class="booking-facts">
        <div><dt>Name</dt><dd><?= e($booking['student_name']) ?></dd></div>
        <div><dt>Email</dt><dd><?= e($booking['student_email']) ?></dd></div>
        <div><dt>Phone</dt><dd><?= e($booking['student_phone']) ?></dd></div>
        <?php if ($booking['student_number']): ?>
          <div><dt>Student no.</dt><dd><?= e($booking['student_number']) ?></dd></div>
        <?php endif; ?>
      </dl>
      <a class="button button-small button-ghost button-block" style="margin-top:12px"
         href="<?= e(url('admin-student.php?id=' . (int) $booking['student_id'])) ?>">
        Full student record
      </a>
    </div>

    <div class="panel">
      <h2>Landlord</h2>
      <dl class="booking-facts">
        <div><dt>Name</dt><dd><?= e($booking['landlord_name']) ?></dd></div>
        <div><dt>Email</dt><dd><?= e($booking['landlord_email']) ?></dd></div>
      </dl>
    </div>

    <?php if (!empty($booking['message'])): ?>
      <div class="panel">
        <h2>Student&rsquo;s message</h2>
        <blockquote><?= e($booking['message']) ?></blockquote>
        <form method="post" style="margin-top:14px"
              onsubmit="return confirm('Remove this message from the booking? A copy is kept in the audit log.');">
          <?= csrf_field() ?>
          <input type="hidden" name="booking_id" value="<?= (int) $booking['id'] ?>">
          <input type="hidden" name="action" value="delete_message">
          <button class="button button-small button-danger" type="submit">Delete message</button>
        </form>
      </div>
    <?php endif; ?>

  </aside>
</section>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
