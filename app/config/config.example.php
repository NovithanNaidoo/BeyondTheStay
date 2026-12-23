<?php
/**
 * BeyondTheStay — configuration template
 * ======================================
 *
 * Copy this file to config.php and fill in the values for your machine:
 *
 *     copy app\config\config.example.php app\config\config.php
 *
 * config.php is gitignored. This file is committed, so it must never
 * contain a real password, API key or secret.
 */

declare(strict_types=1);

return [
    'app_name' => 'BeyondTheStay',

    // Leave null to detect automatically from the request - correct for
    // Apache in htdocs, for php -S, and for a virtual host alike.
    // Set it only if the automatic value is wrong.
    'base_url' => null,

    'environment' => 'development',

    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'name'     => 'beyondthestay',
        'user'     => 'root',
        'password' => '',          // XAMPP default is blank
        'charset'  => 'utf8mb4',
    ],

    'uploads' => [
        'directory'    => dirname(__DIR__, 2) . '/public/uploads',
        'max_bytes'    => 5 * 1024 * 1024,
        'allowed_mime' => ['application/pdf', 'image/jpeg', 'image/png'],
    ],

    // Free key from https://www.pexels.com/api/ — leave blank to use the
    // bundled SVG placeholders instead.
    'images' => [
        'provider'  => 'pexels',
        'api_key'   => '',
        'cache_dir' => dirname(__DIR__, 2) . '/public/assets/img/properties',
    ],

    // Paystack TEST keys only (sk_test_… / pk_test_…). Never a live key.
    /**
     * Outgoing email.
     *
     * Empty host = email disabled. Pages check this and disable their send
     * buttons rather than failing silently, because PHP's mail() on Windows
     * returns success and delivers nothing.
     *
     * For development use Mailtrap (https://mailtrap.io) - a free inbox that
     * catches everything instead of delivering it, so a loop in your code
     * cannot email a real student.
     */
    'mail' => [
        'host'       => '',
        'port'       => 2525,
        'username'   => '',
        'password'   => '',
        'encryption' => 'tls',
        'from_email' => 'noreply@beyondthestay.test',
        'from_name'  => 'BeyondTheStay',
    ],

    'payments' => [
        'provider'       => 'paystack',
        'public_key'     => '',
        'secret_key'     => '',
        'currency'       => 'ZAR',
        'webhook_secret' => '',
    ],
];
