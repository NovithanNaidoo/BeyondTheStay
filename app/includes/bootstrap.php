<?php
declare(strict_types=1);

$config = require dirname(__DIR__) . '/config/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('beyondthestay_session');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; font-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");

function config(?string $key = null, mixed $default = null): mixed
{
    global $config;
    if ($key === null) {
        return $config;
    }
    $value = $config;
    foreach (explode('.', $key) as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            return $default;
        }
        $value = $value[$segment];
    }
    return $value;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $db = config('db');
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $db['host'], $db['port'], $db['name'], $db['charset']);
    $pdo = new PDO($dsn, $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Build a URL for a page inside the application.
 *
 * base_url in config.php can be left NULL, and normally should be. The
 * right value depends entirely on how the app is being served, and getting
 * it wrong produces links that 404 with no obvious cause:
 *
 *   Apache, project in htdocs   ->  /BeyondTheStay/public
 *   php -S localhost:8000       ->  ''        (public IS the root)
 *   a virtual host              ->  ''
 *
 * Rather than make the developer keep that in their head, work it out from
 * the request. SCRIPT_NAME is the path of the running script as the server
 * sees it - '/BeyondTheStay/public/login.php' or just '/login.php' - so its
 * directory is exactly the prefix every other link needs.
 *
 * Setting base_url explicitly still wins, for the case where this guess is
 * wrong (behind a reverse proxy, say).
 */
function url(string $path = ''): string
{
    static $base = null;

    if ($base === null) {
        $configured = config('base_url');

        if (is_string($configured) && $configured !== '') {
            $base = rtrim($configured, '/');
        } else {
            $dir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
            $base = ($dir === '/' || $dir === '.') ? '' : rtrim($dir, '/');
        }
    }

    return $base . '/' . ltrim($path, '/');
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $provided = $_POST['csrf_token'] ?? '';
    if (!is_string($provided) || !hash_equals(csrf_token(), $provided)) {
        http_response_code(419);
        exit('The form expired. Please return to the previous page and try again.');
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function pull_flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

function current_user(): ?array
{
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }
    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        return $cached = null;
    }
    /* student_number and status are included because the dashboard shows
       them. password_hash is deliberately NOT selected: this array ends up
       in scope on every page, and a value that is never fetched cannot be
       printed by mistake. */
    $stmt = db()->prepare(
        'SELECT id, role, first_name, last_name, email, phone,
                student_number, status, verified_at, created_at
         FROM users WHERE id = ? AND status = "active"'
    );
    $stmt->execute([(int) $id]);
    return $cached = ($stmt->fetch() ?: null);
}

function require_auth(?string $role = null): array
{
    $user = current_user();
    if (!$user) {
        flash('warning', 'Please sign in to continue.');
        redirect('login.php');
    }
    if ($role !== null && $user['role'] !== $role) {
        http_response_code(403);
        exit('You do not have permission to view this page.');
    }
    return $user;
}

function is_role(string ...$roles): bool
{
    $user = current_user();
    return $user !== null && in_array($user['role'], $roles, true);
}

function audit(string $action, ?string $entityType = null, ?int $entityId = null, array $details = []): void
{
    $userId = $_SESSION['user_id'] ?? null;
    $stmt = db()->prepare('INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details_json, ip_address) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$userId, $action, $entityType, $entityId, json_encode($details, JSON_UNESCAPED_SLASHES), $_SERVER['REMOTE_ADDR'] ?? null]);
}

function money(float|int|string $amount): string
{
    return 'R ' . number_format((float) $amount, 0, '.', ' ');
}

function booking_status_label(string $status): string
{
    return match ($status) {
        'pending' => 'Awaiting landlord',
        'approved' => 'Approved - deposit due',
        'deposit_held' => 'Deposit securely held',
        'checked_in' => 'Checked in',
        'completed' => 'Completed',
        'rejected' => 'Declined',
        'cancelled' => 'Cancelled',
        default => ucfirst(str_replace('_', ' ', $status)),
    };
}

function validate_password(string $password): ?string
{
    if (strlen($password) < 10) {
        return 'Use at least 10 characters.';
    }
    if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/\d/', $password)) {
        return 'Include an uppercase letter, a lowercase letter and a number.';
    }
    return null;
}

function enforce_login_throttle(): void
{
    $attempts = $_SESSION['login_attempts'] ?? [];
    $cutoff = time() - 600;
    $attempts = array_values(array_filter($attempts, fn ($timestamp) => $timestamp > $cutoff));
    $_SESSION['login_attempts'] = $attempts;
    if (count($attempts) >= 5) {
        http_response_code(429);
        exit('Too many sign-in attempts. Please wait ten minutes and try again.');
    }
}

function register_login_failure(): void
{
    $_SESSION['login_attempts'][] = time();
}

function clear_login_failures(): void
{
    unset($_SESSION['login_attempts']);
}

/**
 * Resolve a property's image to a URL.
 *
 * Two sources end up in properties.cover_image and property_media.media_url:
 * the bundled SVG placeholders that ship with the project, and JPEGs pulled
 * down by database/fetch_images.php. They live in different folders, and
 * nothing in the database says which is which, so decide on the extension.
 *
 * Falls back to a placeholder rather than rendering a broken image, which
 * is what happens if someone clears the cache folder without reseeding.
 */
function property_image(?string $file): string
{
    $file = trim((string) $file);

    if ($file === '') {
        return url('assets/img/property-1.svg');
    }

    // Never let a database value climb out of the image folders.
    $file = basename($file);

    if (str_ends_with(strtolower($file), '.svg')) {
        return url('assets/img/' . $file);
    }

    $cached = dirname(__DIR__, 2) . '/public/assets/img/properties/' . $file;
    if (is_file($cached)) {
        return url('assets/img/properties/' . $file);
    }

    return url('assets/img/property-1.svg');
}

/**
 * Walking time from a rent-and-location guess.
 *
 * Honest about what it is: the schema has no distance column yet, so this
 * is a placeholder so the card layout is complete. It must be replaced with
 * a real figure before anyone is allowed to believe it - a made-up distance
 * to campus is exactly the kind of claim this project exists to argue
 * against. Returns null until then, and the card simply omits the line.
 */
function walk_minutes(array $property): ?int
{
    return null;
}

/**
 * Which booking statuses can follow which.
 *
 * A booking is a state machine, and until now nothing enforced that.
 * The admin override let any status become any other, which is how a
 * booking reached "checked in" with no deposit ever paid - and then told
 * the student their money had been released to the landlord.
 *
 * Cancelled is reachable from any live state, because a booking can
 * always fall through. The terminal states lead nowhere: reopening a
 * finished booking should create a new one, not resurrect the old.
 *
 * @return string[] statuses that may follow $current
 */
function allowed_booking_transitions(string $current): array
{
    return match ($current) {
        'pending'      => ['approved', 'rejected', 'cancelled'],
        'approved'     => ['deposit_held', 'rejected', 'cancelled'],
        'deposit_held' => ['checked_in', 'cancelled'],
        'checked_in'   => ['completed', 'cancelled'],
        'completed'    => [],
        'rejected'     => [],
        'cancelled'    => [],
        default        => [],
    };
}

/**
 * Is this change legal, and does the money support it?
 *
 * Returns null when the move is fine, or a sentence explaining why not.
 *
 * The deposit check is the part that matters. "Checked in" means the
 * student moved in after paying; without a held deposit it means
 * nothing, and the statuses stop describing reality.
 */
function booking_transition_error(string $from, string $to, ?string $depositStatus): ?string
{
    if ($from === $to) {
        return 'The booking is already ' . booking_status_label($to) . '.';
    }

    $allowed = allowed_booking_transitions($from);

    if (!in_array($to, $allowed, true)) {
        if (!$allowed) {
            return booking_status_label($from) . ' is a final state. Create a new booking instead.';
        }

        return sprintf(
            'A booking that is %s cannot become %s. It can only move to: %s.',
            booking_status_label($from),
            booking_status_label($to),
            implode(', ', array_map('booking_status_label', $allowed))
        );
    }

    $paid = in_array((string) $depositStatus, ['held', 'released'], true);

    if ($to === 'checked_in' && !$paid) {
        return 'This booking has no deposit held, so it cannot be checked in. '
             . 'Record the deposit first by moving it to "Deposit securely held".';
    }

    return null;
}
