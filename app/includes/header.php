<?php
/**
 * Shared page shell.
 *
 * Set any of these before including this file:
 *
 *   $pageTitle  string  browser title, without the site name
 *   $pageDesc   string  meta description
 *   $isHome     bool    true only on the home page. The header is
 *                       transparent over the dark hero there and solid
 *                       everywhere else - on a light page a transparent
 *                       header is white text on near-white, invisible
 *                       until you happen to scroll.
 *   $needsMap   bool    reserved for the map view
 */

declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Student accommodation, with your deposit protected';
$pageDesc  = $pageDesc  ?? 'Find inspected student accommodation and book it with your deposit protected until you have moved in.';
$isHome    = $isHome    ?? false;
$needsMap  = $needsMap  ?? false;

$user = current_user();

/**
 * Cache-bust on the stylesheet's own modification time.
 *
 * Browsers hold a stylesheet for a long time. During development that
 * means an edit silently does nothing until someone thinks to hard-reload,
 * which looks exactly like a bug that isn't there. The timestamp changes
 * only when the file does, so caching still works normally between edits.
 */
$cssPath = dirname(__DIR__, 2) . '/public/assets/css/app.css';
$cssVer  = is_file($cssPath) ? (string) filemtime($cssPath) : '1';

/** Where this user's dashboard lives. */
$dashboardPage = match ($user['role'] ?? null) {
    'landlord' => 'landlord.php',
    'admin'    => 'admin.php',
    default    => 'dashboard.php',
};
?>
<!DOCTYPE html>
<html lang="en-ZA">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?> | BeyondTheStay</title>
<meta name="description" content="<?= e($pageDesc) ?>">

<!-- A local prototype handling test payments. It has no business in a -->
<!-- search index. -->
<meta name="robots" content="noindex, nofollow">

<link rel="icon" type="image/svg+xml" href="<?= e(url('assets/img/logo.svg')) ?>">
<link rel="apple-touch-icon" href="<?= e(url('assets/img/logo.svg')) ?>">

<?php
/* No webfont link here on purpose. bootstrap.php sends a Content Security
   Policy with font-src 'self', so a Google Fonts request would be blocked
   by the browser - and loosening the CSP to load a typeface is a poor
   trade. See the note at the top of app.css for self-hosting one. */
?>
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= e($cssVer) ?>">
<script src="<?= e(url('assets/js/app.js')) ?>" defer></script>
</head>
<body<?= $isHome ? '' : ' class="page--inner"' ?>>

<a class="skip-link" href="#main">Skip to content</a>

<header class="site-header<?= $isHome ? '' : ' is-solid' ?>" id="siteHeader">
  <div class="wrap site-header__inner">

    <a class="wordmark" href="<?= e(url('index.php')) ?>" aria-label="BeyondTheStay, home">
      <img class="wordmark__logo" src="<?= e(url('assets/img/logo.svg')) ?>"
           alt="" width="40" height="40" aria-hidden="true">
      <span class="wordmark__text">
        <span class="bts-display wordmark__name">BeyondTheStay</span>
        <span class="bts-eyebrow wordmark__sub">Deposit protected</span>
      </span>
    </a>

    <nav class="site-nav" aria-label="Primary">
      <a href="<?= e(url('properties.php')) ?>">Find a home</a>
      <a href="<?= e(url('how-it-works.php')) ?>">How it works</a>
      <?php if ($user): ?>
        <a href="<?= e(url($dashboardPage)) ?>">Dashboard</a>
        <?php if ($user['role'] === 'admin'): ?>
          <a href="<?= e(url('admin-bookings.php')) ?>">Bookings</a>
          <a href="<?= e(url('reports.php')) ?>">Reports</a>
        <?php endif; ?>
      <?php endif; ?>
    </nav>

    <div class="site-header__actions">
      <?php if ($user): ?>
        <span class="header-who" aria-hidden="true"><?= e($user['first_name'] ?? '') ?></span>
        <a class="btn btn--ghost btn--sm" href="<?= e(url('logout.php')) ?>">Sign out</a>
      <?php else: ?>
        <a class="btn btn--ghost btn--sm" href="<?= e(url('login.php')) ?>">Sign in</a>
        <a class="btn btn--primary site-header__cta" href="<?= e(url('register.php')) ?>">Get started</a>
      <?php endif; ?>

      <button type="button" class="btn btn--ghost menu-toggle" id="menuToggle"
              aria-label="Open menu" aria-expanded="false" aria-controls="mobileNav">
        <svg viewBox="0 0 24 24" class="icon" aria-hidden="true"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
      </button>
    </div>
  </div>

  <nav class="mobile-nav" id="mobileNav" aria-label="Mobile" hidden>
    <a href="<?= e(url('properties.php')) ?>">Find a home</a>
    <a href="<?= e(url('how-it-works.php')) ?>">How it works</a>
    <?php if ($user): ?>
      <a href="<?= e(url($dashboardPage)) ?>">Dashboard</a>
      <?php if ($user['role'] === 'admin'): ?>
        <a href="<?= e(url('reports.php')) ?>">Reports</a>
      <?php endif; ?>
      <a class="btn btn--outline" href="<?= e(url('logout.php')) ?>">Sign out</a>
    <?php else: ?>
      <a href="<?= e(url('login.php')) ?>">Sign in</a>
      <a class="btn btn--primary" href="<?= e(url('register.php')) ?>">Get started</a>
    <?php endif; ?>
  </nav>
</header>

<main id="main">

<?php foreach (pull_flashes() as $notice): ?>
  <div class="wrap">
    <div class="flash flash-<?= e($notice['type']) ?>" role="status"><?= e($notice['message']) ?></div>
  </div>
<?php endforeach; ?>
