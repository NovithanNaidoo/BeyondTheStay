<?php
/**
 * Paystack webhook.
 * =================
 *
 * The backup for payment-callback.php. If a student pays and then closes
 * the tab before being redirected back, the callback never runs and the
 * booking sits unpaid despite the money having moved. Paystack calls
 * this endpoint regardless of what the student's browser does.
 *
 * REACHING IT FROM A LOCAL MACHINE
 *
 * Paystack cannot call localhost. To test this, put a tunnel in front:
 *
 *     ngrok http 80
 *
 * then set the webhook URL in the Paystack dashboard to
 *
 *     https://<your-ngrok-subdomain>.ngrok-free.app/BeyondTheStay/public/webhook-paystack.php
 *
 * Without a tunnel the callback still works for anyone who waits to be
 * redirected, which is most people. This exists for the ones who do not.
 *
 * NO SESSION, NO AUTH
 *
 * Paystack is not logged in and has no cookie. The request is trusted
 * because of its signature and nothing else, so the signature check runs
 * before anything is read out of the payload.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';
require dirname(__DIR__) . '/app/includes/payments.php';

/** Always answer with a status and stop. */
function webhook_done(int $code, string $message): never
{
    http_response_code($code);
    header('Content-Type: text/plain');
    echo $message;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    webhook_done(405, 'POST only');
}

/*
 * The raw bytes, before PHP parses anything. The signature is computed
 * over exactly these - decoding the JSON and re-encoding it produces
 * different bytes and the check fails for reasons that look like a bug
 * in the signing rather than in this code.
 */
$rawBody = file_get_contents('php://input') ?: '';

if (!paystack_signature_valid($rawBody, getallheaders() ?: [])) {
    // No detail in the response: an attacker probing this endpoint
    // learns nothing about why their forgery was rejected.
    audit('payment.webhook_rejected', 'system', null, ['reason' => 'bad signature']);
    webhook_done(401, 'Invalid signature');
}

$event = json_decode($rawBody, true);
if (!is_array($event)) {
    webhook_done(400, 'Malformed payload');
}

$type      = (string) ($event['event'] ?? '');
$data      = $event['data'] ?? [];
$reference = (string) ($data['reference'] ?? '');

if ($reference === '') {
    webhook_done(400, 'No reference');
}

/*
 * Only successful charges are acted on. Everything else is acknowledged
 * with a 200 so Paystack stops retrying - a non-200 means "try again",
 * and there is nothing to retry for an event we simply do not handle.
 */
if ($type !== 'charge.success') {
    webhook_done(200, 'Ignored: ' . $type);
}

$stmt = db()->prepare(
    'SELECT d.*, b.id AS booking_id
     FROM deposits d
     JOIN bookings b ON b.id = d.booking_id
     WHERE d.reference_code = ?'
);
$stmt->execute([$reference]);
$deposit = $stmt->fetch();

if (!$deposit) {
    // Could belong to a different integration sharing the key. Not an
    // error on our side, so do not ask for a retry.
    webhook_done(200, 'Unknown reference');
}

/*
 * Idempotent. Paystack retries on anything that is not a 200, and the
 * callback page may already have processed this payment seconds ago.
 * Handling the same event twice must not hold the deposit twice.
 */
if ($deposit['status'] !== 'not_paid') {
    webhook_done(200, 'Already processed');
}

/*
 * The payload says it succeeded, but the payload is just what arrived at
 * this URL. Ask Paystack directly before touching any money. A valid
 * signature says the message came from them; it does not say the body
 * was not replayed from an earlier one.
 */
try {
    $result = paystack_verify($reference);
} catch (Throwable $e) {
    // A 500 asks Paystack to retry later, which is what we want if their
    // API was briefly unreachable.
    audit('payment.webhook_verify_failed', 'booking', (int) $deposit['booking_id'], ['error' => $e->getMessage()]);
    webhook_done(500, 'Verification failed, please retry');
}

if (!$result['paid']) {
    webhook_done(200, 'Not a successful charge on verification');
}

if (abs((float) $deposit['amount'] - $result['amount']) > 0.01) {
    audit('payment.webhook_amount_mismatch', 'booking', (int) $deposit['booking_id'], [
        'expected' => (float) $deposit['amount'],
        'received' => $result['amount'],
    ]);
    webhook_done(200, 'Amount mismatch, held for review');
}

$pdo = db();
$pdo->beginTransaction();
try {
    $pdo->prepare(
        "UPDATE deposits
         SET status = 'held', paid_at = NOW(), gateway = 'paystack',
             gateway_status = ?, paid_amount = ?, gateway_payload = ?
         WHERE id = ? AND status = 'not_paid'"
    )->execute([$result['status'], $result['amount'], json_encode($result['raw']), $deposit['id']]);

    $pdo->prepare("UPDATE bookings SET status = 'deposit_held', updated_at = NOW() WHERE id = ?")
        ->execute([$deposit['booking_id']]);

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    webhook_done(500, 'Could not record, please retry');
}

audit('payment.webhook_succeeded', 'booking', (int) $deposit['booking_id'], [
    'reference' => $reference,
    'amount'    => $result['amount'],
]);

webhook_done(200, 'OK');
