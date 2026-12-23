<?php
/**
 * Where Paystack sends the student back to.
 *
 * Arriving here proves nothing. Anyone can type this URL, and a student
 * who abandoned the payment page is returned here too. So the reference
 * is taken from the query string and then checked against Paystack
 * directly - their answer is the only thing that counts.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';
require dirname(__DIR__) . '/app/includes/payments.php';
require dirname(__DIR__) . '/app/includes/mailer.php';

$user = require_auth('student');

$reference = trim((string) ($_GET['reference'] ?? $_GET['trxref'] ?? ''));

if ($reference === '') {
    flash('error', 'No payment reference was returned.');
    redirect('dashboard.php');
}

/* Match the reference to a deposit that belongs to this student. A
   reference from somebody else's booking finds nothing. */
$stmt = db()->prepare(
    'SELECT d.*, b.id AS booking_id, b.status AS booking_status, b.student_id
     FROM deposits d
     JOIN bookings b ON b.id = d.booking_id
     WHERE d.reference_code = ? AND b.student_id = ?'
);
$stmt->execute([$reference, $user['id']]);
$deposit = $stmt->fetch();

if (!$deposit) {
    flash('error', 'That payment reference does not match any of your bookings.');
    redirect('dashboard.php');
}

// Already settled by the webhook getting here first. Nothing to redo.
if ($deposit['status'] === 'held') {
    flash('success', 'Your deposit is secured.');
    redirect('dashboard.php');
}

try {
    $result = paystack_verify($reference);
} catch (Throwable $e) {
    audit('payment.verify_failed', 'booking', (int) $deposit['booking_id'], ['error' => $e->getMessage()]);
    flash('error', 'We could not confirm the payment with the gateway: ' . $e->getMessage()
        . ' If money left your account, do not pay again — contact support with reference ' . $reference . '.');
    redirect('dashboard.php');
}

if (!$result['paid']) {
    db()->prepare('UPDATE deposits SET gateway_status = ? WHERE id = ?')
        ->execute([$result['status'], $deposit['id']]);

    audit('payment.not_completed', 'booking', (int) $deposit['booking_id'], [
        'reference' => $reference,
        'status'    => $result['status'],
    ]);

    flash('error', 'The payment was not completed (' . $result['status'] . '). Nothing has been charged.');
    redirect('dashboard.php');
}

/*
 * Paid - but for the right amount?
 *
 * Checking this is not paranoia about Paystack. The amount is set when
 * the transaction is initialised, and a bug on our side that sends the
 * wrong figure would otherwise mark a booking fully paid off a fraction
 * of the deposit. Recorded as a mismatch rather than silently accepted.
 */
$expected = (float) $deposit['amount'];
$actual   = (float) $result['amount'];

if (abs($expected - $actual) > 0.01) {
    db()->prepare("UPDATE deposits SET gateway_status = 'amount_mismatch', paid_amount = ?, gateway_payload = ? WHERE id = ?")
        ->execute([$actual, json_encode($result['raw']), $deposit['id']]);

    audit('payment.amount_mismatch', 'booking', (int) $deposit['booking_id'], [
        'expected' => $expected,
        'received' => $actual,
    ]);

    flash('error', 'The amount received does not match the deposit for this booking. '
        . 'Nothing has been marked paid and support has a record — quote reference ' . $reference . '.');
    redirect('dashboard.php');
}

/* Both updates together or neither. A deposit marked held against a
   booking still sitting at "approved" is the kind of inconsistency that
   takes an afternoon to untangle later. */
$pdo = db();
$pdo->beginTransaction();
try {
    $pdo->prepare(
        "UPDATE deposits
         SET status = 'held', paid_at = NOW(), gateway = 'paystack',
             gateway_status = ?, paid_amount = ?, gateway_payload = ?
         WHERE id = ?"
    )->execute([$result['status'], $actual, json_encode($result['raw']), $deposit['id']]);

    $pdo->prepare("UPDATE bookings SET status = 'deposit_held', updated_at = NOW() WHERE id = ?")
        ->execute([$deposit['booking_id']]);

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    audit('payment.record_failed', 'booking', (int) $deposit['booking_id'], ['error' => $e->getMessage()]);
    flash('error', 'Your payment went through but we could not record it. Contact support with reference ' . $reference . '.');
    redirect('dashboard.php');
}

audit('payment.succeeded', 'booking', (int) $deposit['booking_id'], [
    'reference' => $reference,
    'amount'    => $actual,
]);

// Confirmation email. A failure here must not undo a successful payment.
if (mail_configured() && ($forEmail = booking_for_email((int) $deposit['booking_id']))) {
    email_booking_status($forEmail, 'deposit_held');
}

flash('success', 'Payment received. Your deposit of ' . money($actual)
    . ' is held and will only be released once you confirm your check-in.');

redirect('dashboard.php');
