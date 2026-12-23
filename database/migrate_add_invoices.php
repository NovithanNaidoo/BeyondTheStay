<?php
/**
 * Migration: invoices and sent-email records
 * ==========================================
 *
 *     C:\xampp\php\php.exe database\migrate_add_invoices.php
 *
 * Non-destructive. Creates two tables if they are missing and does nothing
 * if they already exist, so it is safe to run twice.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$pdo = db();
$database = (string) config('db.name');

$tableExists = static function (string $table) use ($pdo, $database): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
    );
    $stmt->execute([$database, $table]);
    return (bool) $stmt->fetchColumn();
};

/* ─────────────────────────────────────────────────────────────────────
   invoices

   An invoice number is not a primary key. It has to be sequential with
   no gaps, it has to be unique forever, and it must never be reused or
   renumbered - an auto-increment id that gets reset by a reinstall does
   not satisfy any of that. So the number is generated and stored.

   The money is stored on the invoice too, rather than read from the
   booking at display time. An invoice is a record of what was charged on
   a given day. If the landlord raises the rent next month, a document
   issued in March must still say what it said in March.
   ───────────────────────────────────────────────────────────────────── */
if ($tableExists('invoices')) {
    echo "invoices: already exists, skipped.\n";
} else {
    $pdo->exec(<<<SQL
    CREATE TABLE invoices (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

        invoice_number VARCHAR(20) NOT NULL UNIQUE
            COMMENT 'BTS-INV-0001. Sequential, never reused, never renumbered.',

        booking_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,

        -- Frozen at issue. Deliberately not read from the booking later.
        deposit_amount DECIMAL(10,2) NOT NULL,
        rent_amount    DECIMAL(10,2) NOT NULL,
        total_amount   DECIMAL(10,2) NOT NULL,
        currency       CHAR(3) NOT NULL DEFAULT 'ZAR',

        -- A copy of who it was billed to, for the same reason. If the
        -- student later changes their surname, the issued document does
        -- not silently change with it.
        billed_to_name  VARCHAR(190) NOT NULL,
        billed_to_email VARCHAR(190) NOT NULL,

        status ENUM('issued','paid','void') NOT NULL DEFAULT 'issued',

        pdf_path VARCHAR(255) NULL COMMENT 'relative to storage/invoices',

        issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        paid_at   DATETIME NULL,
        voided_at DATETIME NULL,

        -- An invoice is never deleted when a booking is. Cancelling a
        -- booking does not un-issue a document that has already been sent
        -- to somebody; it is voided instead.
        CONSTRAINT fk_invoice_booking FOREIGN KEY (booking_id)
            REFERENCES bookings(id) ON DELETE RESTRICT,
        CONSTRAINT fk_invoice_student FOREIGN KEY (student_id)
            REFERENCES users(id) ON DELETE RESTRICT,

        INDEX idx_invoice_booking (booking_id),
        INDEX idx_invoice_student (student_id, issued_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);
    echo "invoices: created.\n";
}

/* ─────────────────────────────────────────────────────────────────────
   sent_emails

   Every message the system sends, recorded. Three reasons this is not
   optional once real email is involved:

     - "I never got it" is the single most common support question, and
       without this the honest answer is "I have no idea"
     - resending must be a deliberate act, not an accident, and you can
       only see a duplicate if you recorded the first one
     - a failed send has to be visible. Mail that silently vanishes is
       worse than mail that errors.

   The body is stored, not just the subject. When a student says the
   invoice was wrong, the question is what was actually sent to them, not
   what the template would produce today.
   ───────────────────────────────────────────────────────────────────── */
if ($tableExists('sent_emails')) {
    echo "sent_emails: already exists, skipped.\n";
} else {
    $pdo->exec(<<<SQL
    CREATE TABLE sent_emails (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

        recipient_email VARCHAR(190) NOT NULL,
        recipient_id    BIGINT UNSIGNED NULL,

        template  VARCHAR(60) NOT NULL COMMENT 'booking_confirmed, invoice_issued, …',
        subject   VARCHAR(255) NOT NULL,
        body_html MEDIUMTEXT NOT NULL,

        -- What it was about, so a booking page can show its own history.
        booking_id BIGINT UNSIGNED NULL,
        invoice_id BIGINT UNSIGNED NULL,

        attachment_name VARCHAR(190) NULL,

        status ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
        error_message VARCHAR(500) NULL,

        sent_by BIGINT UNSIGNED NULL COMMENT 'the admin who pressed send; NULL if automatic',

        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        sent_at    DATETIME NULL,

        -- SET NULL rather than CASCADE throughout: deleting a booking must
        -- not erase the evidence that an email about it was sent.
        CONSTRAINT fk_email_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_email_booking   FOREIGN KEY (booking_id)   REFERENCES bookings(id) ON DELETE SET NULL,
        CONSTRAINT fk_email_invoice   FOREIGN KEY (invoice_id)   REFERENCES invoices(id) ON DELETE SET NULL,
        CONSTRAINT fk_email_sender    FOREIGN KEY (sent_by)      REFERENCES users(id) ON DELETE SET NULL,

        INDEX idx_email_booking (booking_id, created_at),
        INDEX idx_email_status (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    SQL);
    echo "sent_emails: created.\n";
}

echo "\nDone.\n";
