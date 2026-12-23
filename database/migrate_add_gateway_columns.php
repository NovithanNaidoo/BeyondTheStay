<?php
/**
 * Migration: record which gateway took a payment, and what it said.
 *
 *     C:\xampp\php\php.exe database\migrate_add_gateway_columns.php
 *
 * deposits already has reference_code, which becomes the Paystack
 * reference. These columns add what the gateway reported back, so a
 * disagreement between our records and theirs can actually be
 * investigated rather than argued about.
 *
 * Safe to run twice.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$pdo = db();

$existing = array_column($pdo->query('SHOW COLUMNS FROM deposits')->fetchAll(), 'Field');

$columns = [
    'gateway'         => "VARCHAR(30) NULL COMMENT 'paystack, or simulated'",
    'gateway_status'  => "VARCHAR(40) NULL COMMENT 'what the gateway called it: success, failed, abandoned'",
    'paid_amount'     => "DECIMAL(10,2) NULL COMMENT 'what was actually taken, which may differ from amount'",
    'gateway_payload' => "JSON NULL COMMENT 'the verification response, kept for disputes'",
];

$added = 0;
foreach ($columns as $name => $definition) {
    if (in_array($name, $existing, true)) {
        echo "deposits.{$name}: already present, skipped.\n";
        continue;
    }
    $pdo->exec("ALTER TABLE deposits ADD COLUMN {$name} {$definition}");
    echo "deposits.{$name}: added.\n";
    $added++;
}

echo $added === 0
    ? "\nNothing to do.\n"
    : "\nDone. {$added} column(s) added.\n";
