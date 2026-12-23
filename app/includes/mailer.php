<?php
/**
 * Mail, over SMTP, with no dependencies.
 * ======================================
 *
 * WHY NOT mail()
 *
 * PHP's mail() on Windows needs an SMTP server configured in php.ini, and
 * with XAMPP's defaults it returns true and delivers nothing. A function
 * that reports success while silently dropping every message is worse
 * than one that fails, because you only discover it when a student says
 * they never got their invoice.
 *
 * WHY NOT PHPMAILER
 *
 * PHPMailer is the right answer in most projects and needs Composer. This
 * talks SMTP directly instead - about two hundred lines, no install step,
 * and it works on a machine where Composer has never been run. If you
 * later add PHPMailer, send_mail() is the only function that has to
 * change; nothing that calls it knows how the message leaves.
 *
 * WHAT IT DOES NOT DO
 *
 * No queueing, no retry, no bounce handling. A send happens inside the
 * request, so a slow SMTP server makes the page slow. That is acceptable
 * for a handful of admin-triggered emails and would not be acceptable for
 * a newsletter.
 */

declare(strict_types=1);

/**
 * Is outgoing mail configured?
 *
 * Callers use this to disable their own send buttons, so the interface
 * tells the truth about what it can do.
 */
function mail_configured(): bool
{
    return (string) config('mail.host', '') !== ''
        && (string) config('mail.username', '') !== '';
}

/**
 * Send one message and record it.
 *
 * @param array $attachments  [['name' => 'invoice.pdf',
 *                              'content' => '<raw bytes>',
 *                              'type' => 'application/pdf'], ...]
 * @param array $context      booking_id, invoice_id, recipient_id,
 *                            template, sent_by - all optional, used for
 *                            the sent_emails record.
 *
 * @return bool true if the server accepted it.
 */
function send_mail(
    string $toEmail,
    string $toName,
    string $subject,
    string $html,
    array $attachments = [],
    array $context = []
): bool {
    $emailId = record_email_attempt($toEmail, $subject, $html, $attachments, $context);

    if (!mail_configured()) {
        mark_email_failed($emailId, 'Mail is not configured (mail.host or mail.username is empty).');
        return false;
    }

    try {
        smtp_send($toEmail, $toName, $subject, $html, $attachments);
    } catch (Throwable $e) {
        // The exception text can carry the SMTP dialogue, which is useful,
        // but the column is 500 characters and the password must never
        // appear in it. AUTH lines are stripped in smtp_send.
        mark_email_failed($emailId, substr($e->getMessage(), 0, 480));
        return false;
    }

    if ($emailId !== null) {
        db()->prepare("UPDATE sent_emails SET status = 'sent', sent_at = NOW() WHERE id = ?")
            ->execute([$emailId]);
    }

    return true;
}


/* ═══════════════════════════════════════════════════════════════════════
   Recording
   ═══════════════════════════════════════════════════════════════════════ */

/** @return int|null the sent_emails row id, or null if the table is absent. */
function record_email_attempt(
    string $toEmail,
    string $subject,
    string $html,
    array $attachments,
    array $context
): ?int {
    try {
        db()->prepare(
            'INSERT INTO sent_emails
                (recipient_email, recipient_id, template, subject, body_html,
                 booking_id, invoice_id, attachment_name, status, sent_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, "queued", ?)'
        )->execute([
            $toEmail,
            $context['recipient_id'] ?? null,
            $context['template'] ?? 'generic',
            $subject,
            $html,
            $context['booking_id'] ?? null,
            $context['invoice_id'] ?? null,
            $attachments[0]['name'] ?? null,
            $context['sent_by'] ?? null,
        ]);

        return (int) db()->lastInsertId();
    } catch (PDOException) {
        // The table may not have been migrated yet. Not a reason to refuse
        // to send - just a reason not to have a record of it.
        return null;
    }
}

function mark_email_failed(?int $emailId, string $reason): void
{
    if ($emailId === null) {
        return;
    }

    try {
        db()->prepare("UPDATE sent_emails SET status = 'failed', error_message = ? WHERE id = ?")
            ->execute([$reason, $emailId]);
    } catch (PDOException) {
        // Nothing useful to do if even the failure cannot be recorded.
    }
}


/* ═══════════════════════════════════════════════════════════════════════
   SMTP
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * @throws RuntimeException on any protocol or connection failure.
 */
function smtp_send(string $toEmail, string $toName, string $subject, string $html, array $attachments): void
{
    $host       = (string) config('mail.host');
    $port       = (int) config('mail.port', 2525);
    $username   = (string) config('mail.username');
    $password   = (string) config('mail.password');
    $encryption = strtolower((string) config('mail.encryption', 'tls'));
    $fromEmail  = (string) config('mail.from_email', 'noreply@localhost');
    $fromName   = (string) config('mail.from_name', 'BeyondTheStay');

    $transport = $encryption === 'ssl' ? "ssl://{$host}:{$port}" : "{$host}:{$port}";

    $socket = @stream_socket_client($transport, $errno, $errstr, 20);
    if (!$socket) {
        throw new RuntimeException("Could not reach {$host}:{$port} - {$errstr} ({$errno})");
    }
    stream_set_timeout($socket, 20);

    try {
        smtp_expect($socket, 220);

        smtp_command($socket, 'EHLO beyondthestay.local', 250);

        if ($encryption === 'tls') {
            smtp_command($socket, 'STARTTLS', 220);

            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('TLS negotiation failed. Check that the openssl extension is enabled.');
            }

            // The server's capabilities can differ once encrypted, so the
            // handshake is repeated. Skipping this is a classic cause of
            // "authentication not supported" on a server that supports it.
            smtp_command($socket, 'EHLO beyondthestay.local', 250);
        }

        if ($username !== '') {
            smtp_command($socket, 'AUTH LOGIN', 334);
            // Credentials are written straight to the socket, never through
            // smtp_command, so they cannot end up in an exception message.
            fwrite($socket, base64_encode($username) . "\r\n");
            smtp_expect($socket, 334);
            fwrite($socket, base64_encode($password) . "\r\n");
            smtp_expect($socket, 235);
        }

        smtp_command($socket, 'MAIL FROM:<' . $fromEmail . '>', 250);
        smtp_command($socket, 'RCPT TO:<' . $toEmail . '>', 250);
        smtp_command($socket, 'DATA', 354);

        fwrite($socket, build_message($fromEmail, $fromName, $toEmail, $toName, $subject, $html, $attachments));
        fwrite($socket, "\r\n.\r\n");
        smtp_expect($socket, 250);

        smtp_command($socket, 'QUIT', 221);
    } finally {
        fclose($socket);
    }
}

/** @throws RuntimeException if the reply code is not the expected one. */
function smtp_command($socket, string $command, int $expect): void
{
    fwrite($socket, $command . "\r\n");
    smtp_expect($socket, $expect, $command);
}

/** @throws RuntimeException */
function smtp_expect($socket, int $expect, string $after = ''): void
{
    $reply = '';

    // A multi-line reply has a hyphen after the code on every line but the
    // last: "250-SIZE" then "250 HELP". Reading one line only would leave
    // the rest in the buffer and desynchronise everything after it.
    while (($line = fgets($socket, 1024)) !== false) {
        $reply .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }

    $code = (int) substr(trim($reply), 0, 3);

    if ($code !== $expect) {
        $context = $after !== '' ? " after \"{$after}\"" : '';
        throw new RuntimeException("SMTP expected {$expect}{$context}, got: " . trim($reply));
    }
}

/**
 * Build the MIME message.
 *
 * Without attachments this is a single text/html part. With them it
 * becomes multipart/mixed. Base64 for both, with 76-character lines,
 * because an SMTP line over 998 characters is illegal and a long HTML
 * line would silently corrupt the message.
 */
function build_message(
    string $fromEmail,
    string $fromName,
    string $toEmail,
    string $toName,
    string $subject,
    string $html,
    array $attachments
): string {
    $eol      = "\r\n";
    $boundary = 'bts_' . bin2hex(random_bytes(12));

    // Encoded-word for anything non-ASCII in a header, or it arrives as mojibake.
    $encodeHeader = static fn (string $text): string =>
        preg_match('/[\x80-\xFF]/', $text)
            ? '=?UTF-8?B?' . base64_encode($text) . '?='
            : $text;

    $headers = [
        'Date: ' . date('r'),
        'From: ' . $encodeHeader($fromName) . ' <' . $fromEmail . '>',
        'To: ' . ($toName !== '' ? $encodeHeader($toName) . ' <' . $toEmail . '>' : $toEmail),
        'Subject: ' . $encodeHeader($subject),
        'Message-ID: <' . bin2hex(random_bytes(10)) . '@beyondthestay.local>',
        'MIME-Version: 1.0',
    ];

    if (!$attachments) {
        $headers[] = 'Content-Type: text/html; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: base64';

        return implode($eol, $headers) . $eol . $eol
             . chunk_split(base64_encode($html), 76, $eol);
    }

    $headers[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';

    $body  = implode($eol, $headers) . $eol . $eol;
    $body .= 'This is a multi-part message in MIME format.' . $eol . $eol;

    $body .= '--' . $boundary . $eol;
    $body .= 'Content-Type: text/html; charset=UTF-8' . $eol;
    $body .= 'Content-Transfer-Encoding: base64' . $eol . $eol;
    $body .= chunk_split(base64_encode($html), 76, $eol) . $eol;

    foreach ($attachments as $attachment) {
        // basename, so a crafted filename cannot smuggle a path into the
        // Content-Disposition header.
        $name = basename((string) ($attachment['name'] ?? 'attachment'));
        $type = (string) ($attachment['type'] ?? 'application/octet-stream');

        $body .= '--' . $boundary . $eol;
        $body .= 'Content-Type: ' . $type . '; name="' . $name . '"' . $eol;
        $body .= 'Content-Transfer-Encoding: base64' . $eol;
        $body .= 'Content-Disposition: attachment; filename="' . $name . '"' . $eol . $eol;
        $body .= chunk_split(base64_encode((string) $attachment['content']), 76, $eol) . $eol;
    }

    $body .= '--' . $boundary . '--';

    return $body;
}


/* ═══════════════════════════════════════════════════════════════════════
   Templates
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Wrap body content in the house layout.
 *
 * Tables and inline styles, which looks like 2004 and is correct: Outlook
 * ignores most modern CSS, and Gmail strips <style> blocks. Every email
 * client that matters understands a table with inline styles.
 */
function email_layout(string $heading, string $bodyHtml, ?string $buttonLabel = null, ?string $buttonUrl = null): string
{
    $button = '';
    if ($buttonLabel !== null && $buttonUrl !== null) {
        $button = '
        <tr><td style="padding:8px 32px 32px">
          <a href="' . htmlspecialchars($buttonUrl, ENT_QUOTES) . '"
             style="display:inline-block;background:#d9ff69;color:#081510;
                    text-decoration:none;font-weight:700;font-size:15px;
                    padding:13px 26px;border-radius:999px">'
          . htmlspecialchars($buttonLabel, ENT_QUOTES) . '</a>
        </td></tr>';
    }

    return '<!DOCTYPE html>
<html><body style="margin:0;padding:0;background:#f5f3ec;
       font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#081510">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f3ec;padding:28px 12px">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
             style="max-width:580px;background:#ffffff;border-radius:14px;overflow:hidden">

        <tr><td style="background:#0b3b2c;padding:22px 32px">
          <div style="color:#ffffff;font-size:19px;font-weight:700;letter-spacing:.04em">BeyondTheStay</div>
          <div style="color:#bfe0d4;font-size:10px;letter-spacing:.16em;text-transform:uppercase;margin-top:3px">Deposit protected</div>
        </td></tr>

        <tr><td style="padding:32px 32px 8px">
          <h1 style="margin:0 0 14px;font-size:21px;color:#0b3b2c">' . htmlspecialchars($heading, ENT_QUOTES) . '</h1>
          <div style="font-size:15px;line-height:1.6;color:#2b3832">' . $bodyHtml . '</div>
        </td></tr>'
        . $button . '

        <tr><td style="padding:20px 32px 28px;border-top:1px solid #e6e9ee;
                       font-size:12px;line-height:1.6;color:#58635d">
          A demonstration project, not a live service. No accommodation is
          genuinely let through it and no real payment is ever taken.
        </td></tr>

      </table>
    </td></tr>
  </table>
</body></html>';
}

/**
 * Tell a student their booking status changed.
 *
 * @param array $attachments passed through to send_mail
 */
function email_booking_status(array $booking, string $newStatus, array $attachments = [], ?int $sentBy = null): bool
{
    $property = htmlspecialchars((string) $booking['property_title'], ENT_QUOTES);
    $moveIn   = date('j F Y', strtotime((string) $booking['move_in_date']));
    $first    = htmlspecialchars((string) ($booking['student_first_name'] ?? 'there'), ENT_QUOTES);

    // Amounts are stated in the email rather than left to a link. Someone
    // deciding whether they can afford the room should not have to log in
    // to find out what it costs.
    $deposit = htmlspecialchars(money($booking['deposit_amount'] ?? 0), ENT_QUOTES);
    $rent    = htmlspecialchars(money($booking['monthly_rent'] ?? 0), ENT_QUOTES);

    [$subject, $heading, $body, $label] = match ($newStatus) {
        'approved' => [
            'Approved — your deposit is needed to secure the room',
            'Approved. One step left.',
            "<p>Hi {$first},</p>
             <p>The landlord has accepted your request for <strong>{$property}</strong>,
             with a move-in date of <strong>{$moveIn}</strong>.</p>

             <p style='background:#fff6dd;border-left:4px solid #c9a227;padding:14px 16px;border-radius:8px;margin:18px 0'>
               <strong>The room is not held yet.</strong> It is only reserved for
               you once the deposit is paid. Until then it stays listed, and
               another student can book it.
             </p>

             <table role='presentation' cellpadding='0' cellspacing='0' style='width:100%;margin:18px 0;font-size:15px'>
               <tr>
                 <td style='padding:6px 0;color:#58635d'>Deposit due now</td>
                 <td style='padding:6px 0;text-align:right;font-weight:700'>{$deposit}</td>
               </tr>
               <tr>
                 <td style='padding:6px 0;color:#58635d'>Monthly rent thereafter</td>
                 <td style='padding:6px 0;text-align:right'>{$rent}</td>
               </tr>
             </table>

             <p>Your deposit is <strong>held, not handed to the landlord</strong>.
             It is released only once you have moved in and confirmed the place
             matches its listing. If it does not, you raise it first and the
             money stays yours.</p>",
            'Pay the deposit now',
        ],
        'rejected' => [
            'Your booking request was declined',
            'That one did not work out',
            "<p>Hi {$first},</p>
             <p>The landlord has declined your request for <strong>{$property}</strong>.
             It happens for all sorts of reasons, and most of them are not about you
             &mdash; rooms often go while a request is still open.</p>
             <p>Nothing has been charged.</p>",
            'Find another home',
        ],
        'deposit_held' => [
            'Your deposit is secured',
            'Your deposit is held safely',
            "<p>Hi {$first},</p>
             <p>We have your deposit for <strong>{$property}</strong>. It is held,
             not passed to the landlord.</p>
             <p>When you move in on {$moveIn}, check the place over. If it matches
             the listing, confirm your check-in and the deposit is released. If it
             does not, raise it first &mdash; the money stays yours until you release it.</p>",
            'View your booking',
        ],
        'checked_in' => [
            'Check-in confirmed',
            'You are moved in',
            "<p>Hi {$first},</p>
             <p>Your check-in at <strong>{$property}</strong> is confirmed and the
             deposit has been released to the landlord.</p>
             <p>If something is wrong with the accommodation, raise a ticket &mdash;
             a released deposit does not end your tenancy rights.</p>",
            'Raise an issue',
        ],
        'cancelled' => [
            'Your booking has been cancelled',
            'Booking cancelled',
            "<p>Hi {$first},</p>
             <p>Your booking for <strong>{$property}</strong> has been cancelled.
             Any deposit held against it will be refunded.</p>",
            null,
        ],
        default => [
            'Your booking has been updated',
            'Booking updated',
            "<p>Hi {$first},</p>
             <p>The status of your booking for <strong>{$property}</strong> is now
             <strong>" . htmlspecialchars(booking_status_label($newStatus), ENT_QUOTES) . "</strong>.</p>",
            'View your booking',
        ],
    };

    $html = email_layout($heading, $body, $label, $label ? site_url('dashboard.php') : null);

    return send_mail(
        (string) $booking['student_email'],
        (string) ($booking['student_name'] ?? ''),
        $subject,
        $html,
        $attachments,
        [
            'template'     => 'booking_' . $newStatus,
            'booking_id'   => (int) $booking['id'],
            'recipient_id' => (int) $booking['student_id'],
            'sent_by'      => $sentBy,
        ]
    );
}

/**
 * An absolute URL, for links inside an email.
 *
 * url() returns a path, which is useless in a mail client. The host is
 * taken from the request when there is one, and from config otherwise -
 * a CLI script has no HTTP_HOST.
 */
function site_url(string $path = ''): string
{
    $configured = (string) config('site_url', '');
    if ($configured !== '') {
        return rtrim($configured, '/') . '/' . ltrim($path, '/');
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

    return $scheme . '://' . $host . url($path);
}

/**
 * Everything email_booking_status() needs, in one query.
 *
 * Its own function because three different pages trigger a status email
 * and all three need exactly these columns under exactly these names.
 */
function booking_for_email(int $bookingId): ?array
{
    $stmt = db()->prepare(
        'SELECT b.id, b.move_in_date, b.status, b.student_id,
                b.monthly_rent, b.deposit_amount, b.response_deadline,
                u.first_name AS student_first_name,
                CONCAT(u.first_name, " ", u.last_name) AS student_name,
                u.email AS student_email,
                p.title AS property_title
         FROM bookings b
         JOIN users u      ON u.id = b.student_id
         JOIN properties p ON p.id = b.property_id
         WHERE b.id = ?'
    );
    $stmt->execute([$bookingId]);

    return $stmt->fetch() ?: null;
}
