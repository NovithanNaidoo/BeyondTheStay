<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/includes/bootstrap.php';

$pageTitle = 'Privacy notice';
require dirname(__DIR__) . '/app/includes/header.php';
?>

<div class="wrap page-head">
  <p class="bts-eyebrow section__eyebrow">Privacy notice</p>
  <h1 class="bts-display">Your information should have a clear purpose.</h1>
</div>

<section class="section">
  <div class="wrap">
    <div class="prose">

      <div class="notice-box">
        <p>
          <strong>This is a demonstration build, not a live service.</strong>
          Do not enter a real identity document, a real bank detail, or
          anything you would mind seeing in a test database.
        </p>
      </div>

      <h2>What is collected</h2>
      <p>
        Account details, whether you register as a student or a landlord,
        booking activity, and any documents you choose to upload. Nothing is
        collected that the accommodation workflow does not use.
      </p>

      <h2>What it is used for</h2>
      <p>
        Signing you in, verifying a property or a landlord, processing a
        booking, telling you what has happened to your deposit, and spotting
        fraud. It is not sold, shared with advertisers, or used to build a
        profile of you.
      </p>

      <h2>Payment information</h2>
      <p>
        Card details are never seen by this application. Payment runs through
        the gateway, which returns a reference code; that reference is what is
        stored here. In this build the gateway is in test mode throughout, so
        no real card is ever charged.
      </p>

      <h2>How long it is kept</h2>
      <p>
        Demonstration data is deleted once it has served its purpose. You can
        see everything held about you from your own dashboard. Administrators
        see only what verification requires.
      </p>

      <h2>What a real deployment would need</h2>
      <p>
        South Africa&rsquo;s POPIA would apply to a live version of this, and
        meeting it would mean more than this page: a lawful basis recorded for
        each purpose, consent captured and revocable, a documented breach
        procedure, retention periods actually enforced in code, and a named
        Information Officer. None of that is in place here, because nothing
        here is real.
      </p>

    </div>
  </div>
</section>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
