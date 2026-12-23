</main>

<footer class="site-footer">
  <div class="wrap">
    <div class="footer-grid">

      <div>
        <span class="wordmark">
          <img class="wordmark__logo" src="<?= e(url('assets/img/logo.svg')) ?>"
               alt="" width="40" height="40" aria-hidden="true">
          <span class="wordmark__text">
            <span class="bts-display wordmark__name wordmark__name--light">BeyondTheStay</span>
            <span class="bts-eyebrow wordmark__sub wordmark__sub--light">Deposit protected</span>
          </span>
        </span>
        <p class="footer-blurb">
          Student accommodation you can book without handing your deposit to
          a stranger. The money is held until you have moved in and confirmed
          the place is what was advertised.
        </p>
      </div>

      <div>
        <h2 class="bts-eyebrow footer-heading">For students</h2>
        <ul class="footer-list">
          <li><a href="<?= e(url('properties.php')) ?>">Find a home</a></li>
          <li><a href="<?= e(url('how-it-works.php')) ?>">How it works</a></li>
          <li><a href="<?= e(url('register.php')) ?>">Create an account</a></li>
          <li><a href="<?= e(url('login.php')) ?>">Sign in</a></li>
        </ul>
      </div>

      <div>
        <h2 class="bts-eyebrow footer-heading">For landlords</h2>
        <ul class="footer-list">
          <li><a href="<?= e(url('register.php?role=landlord')) ?>">List a property</a></li>
          <li><a href="<?= e(url('how-it-works.php')) ?>">How deposits are protected</a></li>
          <li><a href="<?= e(url('how-it-works.php')) ?>">Verification</a></li>
        </ul>
      </div>

      <div>
        <h2 class="bts-eyebrow footer-heading">Legal</h2>
        <ul class="footer-list">
          <li><a href="<?= e(url('privacy.php')) ?>">Privacy notice</a></li>
        </ul>
      </div>
    </div>

    <div class="footer-legal">
      <p class="footer-built">
        Built by Novithan Naidoo &middot;
        <a href="https://beyondthebugs.netlify.app">beyondthebugs.netlify.app</a>
      </p>
    </div>
  </div>
</footer>

</body>
</html>
