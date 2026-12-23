<?php
/**
 * Migration: allow 'openverse' as a property_media source.
 *
 *     C:\xampp\php\php.exe database\migrate_add_openverse_source.php
 *
 * property_media.source is an ENUM, so a value not listed in it is
 * rejected by MySQL - in strict mode with an error, and otherwise by
 * silently storing an empty string, which is worse. The image fetcher
 * now has an Openverse provider, so the column has to know about it.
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

$column = $pdo->query("SHOW COLUMNS FROM property_media LIKE 'source'")->fetch();

if (!$column) {
    exit("property_media has no source column. Run database/install.php first.\n");
}

if (str_contains((string) $column['Type'], "'openverse'")) {
    exit("Already migrated - 'openverse' is an accepted value. Nothing to do.\n");
}

$pdo->exec(
    "ALTER TABLE property_media
     MODIFY source ENUM('upload','pexels','unsplash','openverse','placeholder')
     NOT NULL DEFAULT 'upload'"
);

echo "Done. property_media.source now accepts 'openverse'.\n";
