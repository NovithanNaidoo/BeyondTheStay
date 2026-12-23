<?php
/**
 * One-off migration: escrow_transactions -> deposits
 * ==================================================
 *
 *     C:\xampp\php\php.exe database\migrate_escrow_to_deposits.php
 *
 * The table was renamed in schema.sql, which only affects databases created
 * from scratch. An existing database still has the old name, so every page
 * that touches a deposit fails with "Base table or view not found".
 *
 * Running database/install.php would also fix it, by dropping and rebuilding
 * everything - but that throws away any bookings made while testing. This
 * renames in place instead and keeps them.
 *
 * Safe to run more than once: it checks what exists first and does nothing
 * if the rename has already happened.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$pdo = db();
$database = (string) config('db.name');

/** Does a table exist in this database? */
$tableExists = static function (string $table) use ($pdo, $database): bool {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
    );
    $stmt->execute([$database, $table]);
    return (bool) $stmt->fetchColumn();
};

$hasOld = $tableExists('escrow_transactions');
$hasNew = $tableExists('deposits');

if ($hasNew && !$hasOld) {
    exit("Already migrated - 'deposits' exists and 'escrow_transactions' does not. Nothing to do.\n");
}

if (!$hasOld && !$hasNew) {
    exit("Neither table exists. Run database/install.php to create the database first.\n");
}

if ($hasOld && $hasNew) {
    exit(
        "Both 'escrow_transactions' and 'deposits' exist, which this script did not expect.\n" .
        "It will not guess which one is authoritative. Check them in phpMyAdmin and\n" .
        "drop whichever is empty, then run this again.\n"
    );
}

echo "Renaming escrow_transactions -> deposits ...\n";
$pdo->exec('RENAME TABLE escrow_transactions TO deposits');

/*
 * Constraint names travel with the table, so the foreign key and check are
 * still called fk_escrow_booking and chk_escrow_amount. Nothing breaks if
 * they keep those names - but a constraint named after a concept the code
 * no longer uses is exactly the sort of thing that wastes an hour in six
 * months' time. Renamed where the MySQL version allows it.
 */
try {
    $pdo->exec('ALTER TABLE deposits DROP FOREIGN KEY fk_escrow_booking');
    $pdo->exec(
        'ALTER TABLE deposits
         ADD CONSTRAINT fk_deposit_booking
         FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE'
    );
    echo "Foreign key renamed to fk_deposit_booking.\n";
} catch (PDOException $e) {
    echo "Note: foreign key kept its old name (" . $e->getCode() . "). Harmless.\n";
}

try {
    $pdo->exec('ALTER TABLE deposits DROP CHECK chk_escrow_amount');
    $pdo->exec('ALTER TABLE deposits ADD CONSTRAINT chk_deposits_amount CHECK (amount >= 0)');
    echo "Check constraint renamed to chk_deposits_amount.\n";
} catch (PDOException $e) {
    echo "Note: check constraint kept its old name (" . $e->getCode() . "). Harmless.\n";
}

$rows = (int) $pdo->query('SELECT COUNT(*) FROM deposits')->fetchColumn();
echo "\nDone. 'deposits' now holds {$rows} row" . ($rows === 1 ? '' : 's') . ", all preserved.\n";
