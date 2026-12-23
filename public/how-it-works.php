<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/includes/bootstrap.php';

$pageTitle = 'How it works';
$pageDesc  = 'How BeyondTheStay protects a student deposit until check-in.';
require dirname(__DIR__) . '/app/includes/header.php';
?>

<div class="wrap page-head">
  <p class="bts-eyebrow section__eyebrow">Transparent by design</p>
  <h1 class="bts-display">From search to check-in, every step is visible.</h1>
  <p class="section__lede">
    The deposit is the part that goes wrong, so it is the part this is built
    around. Here is exactly who holds your money, and when it moves.
  </p>
</div>

<section class="section">
  <div class="wrap">
    <ol class="steps">
      <li class="reveal">
        <div class="step">
          <span class="bts-display step__n">01</span>
          <h2 class="bts-display step__t">Search</h2>
          <p class="step__b">
            Filter by city, institution, budget and NSFAS accreditation. Homes
            that have not been verified are still shown &mdash; and labelled as
            such, so the choice is yours rather than ours.
          </p>
        </div>
      </li>
      <li class="reveal">
        <div class="step" style="padding-left:3%">
          <span class="bts-display step__n">02</span>
          <h2 class="bts-display step__t">Request</h2>
          <p class="step__b">
            Send a request with your move-in date. It costs nothing. The
            landlord has a deadline to answer, so a request cannot sit ignored
            while you turn down other places waiting on a reply.
          </p>
        </div>
      </li>
      <li class="reveal">
        <div class="step" style="padding-left:6%">
          <span class="bts-display step__n">03</span>
          <h2 class="bts-display step__t">Pay the deposit</h2>
          <p class="step__b">
            Once accepted, you pay the deposit here. It is held, not forwarded.
            The landlord can see that it has been paid &mdash; which is what
            they actually need &mdash; without being able to touch it.
          </p>
        </div>
      </li>
      <li class="reveal">
        <div class="step" style="padding-left:9%">
          <span class="bts-display step__n">04</span>
          <h2 class="bts-display step__t">Move in, then release</h2>
          <p class="step__b">
            You confirm you have moved in and the home matches the listing.
            Only then does the money move. If it does not match, you raise it
            first &mdash; and the deposit is still yours while you do.
          </p>
        </div>
      </li>
    </ol>
  </div>
</section>

<section class="section section--sunken">
  <div class="wrap">
    <div class="security-band">
      <div>
        <p class="bts-eyebrow section__eyebrow">Under the bonnet</p>
        <h2 class="bts-display">Trust is a workflow, not a badge.</h2>
        <p class="section__lede">
          A verified tick means nothing on its own. These are the controls that
          sit behind it.
        </p>
      </div>
      <ul>
        <li>Role-based access, checked on the server rather than hidden in the interface</li>
        <li>Passwords hashed with a modern algorithm; every query parameterised</li>
        <li>CSRF tokens on every form that changes something</li>
        <li>Uploaded documents checked for type and size, stored under a random name, and barred from executing</li>
        <li>An audit log recording who released a deposit, and when</li>
      </ul>
    </div>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <div class="notice-box">
      <p>
        <strong>This is a demonstration build.</strong>
        Listings are sample data, no accommodation is genuinely available
        through it, and the payment gateway runs in test mode. No real money
        moves at any point, and nothing here should be treated as a live
        service.
      </p>
    </div>
  </div>
</section>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
