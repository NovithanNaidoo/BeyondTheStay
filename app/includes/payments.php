<?php
/**
 * Paystack, in test mode.
 * =======================
 *
 * THE FLOW
 *
 *   1. pay.php asks Paystack to initialise a transaction and gets back an
 *      authorisation URL
 *   2. the student is sent there and pays with a test card
 *   3. Paystack returns them to payment-callback.php
 *   4. we ask Paystack what actually happened, and only then record it
 *
 * Step 4 is the whole point. The student coming back to the callback URL
 * proves nothing - anyone can type that URL. The only thing that says a
 * payment happened is Paystack's own answer when we ask it.
 *
 * AMOUNTS
 *
 * Paystack works in the currency's smallest unit, so R6 100 is sent as
 * 610000 cents. Getting this wrong is a factor-of-100 error in either
 * direction, so the conversion happens in exactly one place, below.
 *
 * NOTHING HERE IS FOR REAL MONEY
 *
 * Test keys only. The checks that would matter with live keys - amount
 * reconciliation, signature verification, replay protection - are
 * implemented anyway, because the point of building it is to build it
 * properly.
 */

declare(strict_types=1);

/** Is a gateway configured? Pages use this to decide what to offer. */
function payments_configured(): bool
{
    return (string) config('payments.secret_key', '') !== '';
}

/** True when the configured key is a test key. */
function payments_in_test_mode(): bool
{
    return str_starts_with((string) config('payments.secret_key', ''), 'sk_test_');
}

/**
 * Rand to cents.
 *
 * round() before casting, because (int) truncates: (int)(61.0 * 100) can
 * be 6099 when the float is 60.999999. That is one cent on a small
 * amount and a reconciliation failure on a large one.
 */
function to_minor_unit(float $amount): int
{
    return (int) round($amount * 100);
}

/** Cents back to rand. */
function from_minor_unit(int $minor): float
{
    return $minor / 100;
}

/**
 * Our own reference for a transaction.
 *
 * Carries the booking id so a payment can be traced back without a
 * lookup, plus random bytes so it cannot be guessed or collided with.
 */
function payment_reference(int $bookingId): string
{
    return sprintf('BTS-%d-%s', $bookingId, strtoupper(bin2hex(random_bytes(5))));
}

/**
 * Start a transaction.
 *
 * @return array{authorization_url:string, reference:string}
 * @throws RuntimeException
 */
function paystack_initialize(string $email, float $amountRand, string $reference, string $callbackUrl): array
{
    $response = paystack_request('POST', '/transaction/initialize', [
        'email'        => $email,
        'amount'       => to_minor_unit($amountRand),
        'currency'     => (string) config('payments.currency', 'ZAR'),
        'reference'    => $reference,
        'callback_url' => $callbackUrl,
    ]);

    $data = $response['data'] ?? [];

    if (empty($data['authorization_url'])) {
        throw new RuntimeException('Paystack did not return a payment link.');
    }

    return [
        'authorization_url' => (string) $data['authorization_url'],
        'reference'         => (string) ($data['reference'] ?? $reference),
    ];
}

/**
 * Ask Paystack what happened to a transaction.
 *
 * @return array{paid:bool, status:string, amount:float, currency:string, raw:array}
 * @throws RuntimeException
 */
function paystack_verify(string $reference): array
{
    $response = paystack_request('GET', '/transaction/verify/' . rawurlencode($reference));
    $data     = $response['data'] ?? [];

    $status = (string) ($data['status'] ?? 'unknown');

    return [
        'paid'     => $status === 'success',
        'status'   => $status,
        'amount'   => from_minor_unit((int) ($data['amount'] ?? 0)),
        'currency' => (string) ($data['currency'] ?? ''),
        'raw'      => is_array($data) ? $data : [],
    ];
}

/**
 * Is this webhook genuinely from Paystack?
 *
 * The signature is an HMAC of the RAW request body. It has to be the raw
 * body - decoding the JSON and re-encoding it produces different bytes
 * and the comparison fails for reasons that look like a bug in the
 * signing rather than in the code.
 *
 * Two header formats exist. X-Paystack-Signature is a plain hex
 * HMAC-SHA512 and is the one most integrations still receive; the newer
 * Paystack-Signature carries a timestamp and a key id. Both are accepted
 * here, because which one arrives depends on the dashboard's settings
 * rather than on anything this code controls.
 *
 * hash_equals, not ===, so the comparison takes the same time whether
 * the first byte is wrong or the last.
 */
function paystack_signature_valid(string $rawBody, array $headers): bool
{
    $secret = (string) config('payments.secret_key', '');
    if ($secret === '') {
        return false;
    }

    // Header names arrive in whatever case the server felt like.
    $lower = [];
    foreach ($headers as $name => $value) {
        $lower[strtolower((string) $name)] = (string) $value;
    }

    $expected = hash_hmac('sha512', $rawBody, $secret);

    if (!empty($lower['x-paystack-signature'])) {
        return hash_equals($expected, trim($lower['x-paystack-signature']));
    }

    if (!empty($lower['paystack-signature'])) {
        /* Format: "t=1699999999,v1=<hex>". Only the v1 part is compared;
           the timestamp is read but not enforced here, because a local
           machine's clock is not reliable enough to reject on. */
        foreach (explode(',', $lower['paystack-signature']) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 'v1' && $value !== '') {
                return hash_equals($expected, $value);
            }
        }
    }

    return false;
}

/**
 * One call to the Paystack API.
 *
 * @throws RuntimeException with a message safe to show a user.
 */
function paystack_request(string $method, string $path, array $payload = []): array
{
    $secret = (string) config('payments.secret_key', '');
    if ($secret === '') {
        throw new RuntimeException('No Paystack secret key is configured.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The cURL extension is required to reach Paystack.');
    }

    $ch = curl_init('https://api.paystack.co' . $path);

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $secret,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        // Certificate verification stays on. Turning it off is the usual
        // "fix" for a local cURL that has no CA bundle, and it means any
        // machine on the network can impersonate the payment gateway.
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];

    if ($method === 'POST') {
        $options[CURLOPT_POST]       = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
    }

    curl_setopt_array($ch, $options);

    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        /* The most common cause on XAMPP is a missing CA bundle, which
           produces a certificate error rather than anything that reads
           like one. Say so, because the generic message sends people
           looking in the wrong place for an hour. */
        throw new RuntimeException(
            'Could not reach Paystack: ' . $error
            . (str_contains(strtolower($error), 'certificate')
                ? ' — this is usually a missing CA bundle in php.ini (curl.cainfo).'
                : '')
        );
    }

    $decoded = json_decode((string) $body, true);

    if (!is_array($decoded)) {
        throw new RuntimeException('Paystack returned a response that is not JSON (HTTP ' . $status . ').');
    }

    if (($decoded['status'] ?? false) !== true) {
        throw new RuntimeException((string) ($decoded['message'] ?? 'Paystack rejected the request.'));
    }

    return $decoded;
}
