<?php
/**
 * Invoice creation.
 *
 * Kept out of bootstrap.php because most pages never issue an invoice,
 * and bootstrap runs on every request.
 */

declare(strict_types=1);

/**
 * Next invoice number.
 *
 * Format BTS-INV-0001. Taken from the highest number already issued
 * rather than from COUNT(*), because a voided invoice still occupies its
 * number and counting rows would hand the same number out twice.
 *
 * The SELECT and the INSERT that follows it must run inside the same
 * transaction, or two admins pressing the button at the same moment both
 * read the same highest number. The UNIQUE key on invoice_number is the
 * backstop: the second INSERT fails rather than quietly duplicating.
 */
function next_invoice_number(PDO $pdo): string
{
    $latest = $pdo->query(
        "SELECT invoice_number FROM invoices
         WHERE invoice_number LIKE 'BTS-INV-%'
         ORDER BY CAST(SUBSTRING(invoice_number, 9) AS UNSIGNED) DESC
         LIMIT 1"
    )->fetchColumn();

    $next = $latest ? ((int) substr((string) $latest, 8)) + 1 : 1;

    return sprintf('BTS-INV-%04d', $next);
}

/**
 * Issue an invoice for a booking.
 *
 * Returns the new invoice id, or the existing one if this booking has
 * already been invoiced and not voided. Issuing twice for the same
 * booking would mean two documents claiming the same money is owed.
 *
 * @throws RuntimeException when the booking does not exist.
 */
function issue_invoice(int $bookingId, int $issuedBy): int
{
    $pdo = db();

    $existing = $pdo->prepare(
        "SELECT id FROM invoices WHERE booking_id = ? AND status <> 'void' LIMIT 1"
    );
    $existing->execute([$bookingId]);
    if ($id = $existing->fetchColumn()) {
        return (int) $id;
    }

    $stmt = $pdo->prepare(
        'SELECT b.id, b.student_id, b.monthly_rent, b.deposit_amount,
                CONCAT(u.first_name, " ", u.last_name) AS student_name,
                u.email AS student_email
         FROM bookings b
         JOIN users u ON u.id = b.student_id
         WHERE b.id = ?'
    );
    $stmt->execute([$bookingId]);
    $booking = $stmt->fetch();

    if (!$booking) {
        throw new RuntimeException('Booking ' . $bookingId . ' does not exist.');
    }

    $deposit = (float) $booking['deposit_amount'];
    $rent    = (float) $booking['monthly_rent'];

    $pdo->beginTransaction();
    try {
        $number = next_invoice_number($pdo);

        $pdo->prepare(
            'INSERT INTO invoices
                (invoice_number, booking_id, student_id,
                 deposit_amount, rent_amount, total_amount,
                 billed_to_name, billed_to_email, status, issued_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, "issued", NOW())'
        )->execute([
            $number,
            $bookingId,
            (int) $booking['student_id'],
            $deposit,
            $rent,
            $deposit + $rent,
            $booking['student_name'],
            $booking['student_email'],
        ]);

        $invoiceId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    audit('invoice.issued', 'invoice', $invoiceId, [
        'booking_id' => $bookingId,
        'number'     => $number,
        'total'      => $deposit + $rent,
    ]);

    return $invoiceId;
}

/**
 * Fetch one invoice with the context needed to render it.
 */
function get_invoice(int $invoiceId): ?array
{
    $stmt = db()->prepare(
        'SELECT i.*,
                b.move_in_date, b.status AS booking_status,
                p.title AS property_title, p.address_line, p.suburb, p.city, p.province
         FROM invoices i
         JOIN bookings b   ON b.id = i.booking_id
         JOIN properties p ON p.id = b.property_id
         WHERE i.id = ?'
    );
    $stmt->execute([$invoiceId]);

    return $stmt->fetch() ?: null;
}

/**
 * Render an invoice to an HTML string, for attaching to an email.
 *
 * Output buffering around the same template the web page uses, so the
 * attachment and the on-screen document can never drift apart.
 *
 * @return string|null null if the invoice does not exist.
 */
function render_invoice_html(int $invoiceId): ?string
{
    $invoice = get_invoice($invoiceId);
    if (!$invoice) {
        return null;
    }

    $standalone = false;   // no Back or Print buttons in an attachment
    $backUrl    = '';

    ob_start();
    require dirname(__DIR__) . '/views/invoice-document.php';

    return (string) ob_get_clean();
}
