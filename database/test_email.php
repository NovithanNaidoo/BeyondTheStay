<?php
/**
 * Send one test email and report exactly what happened.
 *
 *     C:\xampp\php\php.exe database\test_email.php you@example.com
 *
 * Worth having because the alternative way to test email is to create a
 * booking, approve it as a landlord, and hope — and when nothing arrives
 * you still do not know whether the fault was the SMTP settings, the
 * template, or the booking never triggering a send at all. This tests
 * one thing.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';
require dirname(__DIR__) . '/app/includes/mailer.php';

$to = $argv[1] ?? '';

if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
    exit("Usage: php database\\test_email.php you@example.com\n");
}

$host = (string) config('mail.host', '');
$user = (string) config('mail.username', '');
$from = (string) config('mail.from_email', '');
$pass = (string) config('mail.password', '');

echo "Host:     " . ($host ?: '(not set)') . "\n";
echo "Port:     " . config('mail.port', '(not set)') . "\n";
echo "Username: " . ($user ?: '(not set)') . "\n";
echo "From:     " . ($from ?: '(not set)') . "\n";
echo "Password: " . ($pass !== '' ? str_repeat('*', strlen($pass)) . ' (' . strlen($pass) . ' chars)' : '(not set)') . "\n";
echo "To:       {$to}\n\n";

/* ── Problems worth catching before bothering the server ─────────── */
$problems = [];

if ($host === '' || $user === '' || $pass === '') {
    $problems[] = 'host, username and password must all be set in app/config/config.php';
}

if (str_contains($host, 'gmail')) {
    if ($from !== '' && strcasecmp($from, $user) !== 0) {
        $problems[] = "Gmail requires from_email to match username. "
                    . "You have from_email '{$from}' and username '{$user}'.";
    }
    if ($pass !== '' && str_contains($pass, ' ')) {
        $problems[] = 'The app password still contains spaces. Google shows it in '
                    . 'groups of four for readability - remove them.';
    }
    if ($pass !== '' && !str_contains($pass, ' ') && strlen($pass) !== 16) {
        $problems[] = 'A Google app password is 16 characters; yours is ' . strlen($pass)
                    . '. You may have pasted your normal Google password, which will not work.';
    }
}

if ($problems) {
    echo "Stopping — fix these first:\n";
    foreach ($problems as $problem) {
        echo "  · {$problem}\n";
    }
    exit(1);
}

echo "Sending...\n\n";

$html = email_layout(
    'Email is working',
    '<p>If you are reading this, BeyondTheStay can send mail.</p>
     <p>Sent at ' . date('H:i') . ' on ' . date('j F Y') . ' from your local XAMPP install.</p>
     <p>Booking confirmations, approval notices and invoices will arrive the
     same way from now on.</p>',
    'Open the dashboard',
    site_url('dashboard.php')
);

$ok = send_mail($to, '', 'BeyondTheStay — test email', $html, [], ['template' => 'test']);

if ($ok) {
    echo "Sent. Check {$to}, including the spam folder — the first message\n";
    echo "from a new sender often lands there.\n";
    exit(0);
}

/* Pull the reason back out of the log rather than making the person go
   and look for it. */
try {
    $row = db()->query(
        "SELECT error_message FROM sent_emails
         WHERE status = 'failed' ORDER BY id DESC LIMIT 1"
    )->fetch();
    $reason = $row['error_message'] ?? 'no reason recorded';
} catch (Throwable) {
    $reason = 'no reason recorded (the sent_emails table may be missing)';
}

echo "FAILED: {$reason}\n\n";

$lower = strtolower($reason);

if (str_contains($lower, '535') || str_contains($lower, 'username and password')) {
    echo "That is Gmail rejecting the credentials. Almost always one of:\n";
    echo "  · the app password was mistyped, or spaces were left in\n";
    echo "  · 2-Step Verification is off, so the password is not valid\n";
    echo "  · your normal Google password was used instead of an app password\n";
} elseif (str_contains($lower, 'certificate') || str_contains($lower, 'ssl')) {
    echo "A TLS problem. XAMPP often ships without a CA bundle. Download\n";
    echo "cacert.pem from curl.se/docs/caextract.html, save it somewhere like\n";
    echo "C:\\xampp\\php\\extras\\ssl\\cacert.pem, and point php.ini at it:\n";
    echo "  curl.cainfo = \"C:\\xampp\\php\\extras\\ssl\\cacert.pem\"\n";
    echo "  openssl.cafile = \"C:\\xampp\\php\\extras\\ssl\\cacert.pem\"\n";
    echo "Then restart Apache.\n";
} elseif (str_contains($lower, 'could not reach') || str_contains($lower, 'timed out')) {
    echo "Nothing answered on that host and port. Check the values, and check\n";
    echo "whether your firewall or network blocks outbound port 587 — some\n";
    echo "campus and office networks do.\n";
}

exit(1);
