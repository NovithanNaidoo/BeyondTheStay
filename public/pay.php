<?php
/**
 * Start a deposit payment.
 *
 * Creates a reference, asks Paystack for a payment link, and sends the
 * student there. Nothing is marked paid here - that only happens after
 * Paystack is asked what actually occurred.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';
require dirname(__DIR__) . '/app/includes/payments.php';

$user = require_auth('student');

$bookingId = filter_input(INPUT_GET, 'booking_id', FILTER_VALIDATE_INT)
          ?: filter_input(INPUT_POST, 'booking_id', FILTER_VALIDATE_INT);

if (!$bookingId) {
    http_response_code(400);
    exit('No booking specified.');
}

if (!payments_configured()) {
    flash('error', 'Online payment is not set up yet.');
    redirect('dashboard.php');
}

/*
 * The booking must belong to this student. Checked against student_id
 * rather than trusting the id in the URL - otherwise anyone could pay
 * for, and thereby confirm, somebody else's booking.
 */
$stmt = db()->prepare(
    'SELECT b.*, d.id AS deposit_id, d.status AS deposit_status,
            p.title AS property_title
     FROM bookings b
     JOIN deposits d   ON d.booking_id = b.id
     JOIN properties p ON p.id = b.property_id
     WHERE b.id = ? AND b.student_id = ?'
);
$stmt->execute([$bookingId, $user['id']]);
$booking = $stmt->fetch();

if (!$booking) {
    http_response_code(404);
    exit('Booking not found.');
}

if ($booking['status'] !== 'approved') {
    flash('error', 'That booking is not waiting for a deposit.');
    redirect('dashboard.php');
}

if ($booking['deposit_status'] !== 'not_paid') {
    flash('info', 'This deposit has already been paid.');
    redirect('dashboard.php');
}

/*
 * A fresh reference each attempt. Reusing one from an abandoned attempt
 * makes Paystack reject it as a duplicate, which presents to the student
 * as the pay button simply not working.
 */
$reference = payment_reference($bookingId);

db()->prepare(
    "UPDATE deposits
     SET reference_code = ?, gateway = 'paystack', gateway_status = 'pending'
     WHERE id = ?"
)->execute([$reference, $booking['deposit_id']]);

$scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$callback = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . url('payment-callback.php');

try {
    $payment = paystack_initialize(
        (string) $user['email'],
        (float) $booking['deposit_amount'],
        $reference,
        $callback
    );
} catch (Throwable $e) {
    audit('payment.initialise_failed', 'booking', $bookingId, ['error' => $e->getMessage()]);
    flash('error', 'Could not start the payment: ' . $e->getMessage());
    redirect('dashboard.php');
}

audit('payment.initialised', 'booking', $bookingId, [
    'reference' => $reference,
    'amount'    => (float) $booking['deposit_amount'],
]);

// Off to Paystack's hosted page. Card details never touch this server.
header('Location: ' . $payment['authorization_url']);
exit;
