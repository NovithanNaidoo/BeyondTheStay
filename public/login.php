<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/includes/bootstrap.php';
if ($signedIn = current_user()) { redirect($signedIn['role'] === 'landlord' ? 'landlord.php' : ($signedIn['role'] === 'admin' ? 'admin.php' : 'dashboard.php')); }
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    enforce_login_throttle();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $errors[] = 'Enter a valid email address and password.';
    } else {
        $stmt = db()->prepare("SELECT id, password_hash, status FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $account = $stmt->fetch();
        if (!$account || $account['status'] !== 'active' || !password_verify($password, $account['password_hash'])) {
            register_login_failure();
            $errors[] = 'The email or password is incorrect.';
        } else {
            clear_login_failures();
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $account['id'];
            audit('user.login', 'user', (int) $account['id']);
            flash('success', 'Welcome back.');
            $roleStmt = db()->prepare('SELECT role FROM users WHERE id = ?');
            $roleStmt->execute([(int) $account['id']]);
            $role = $roleStmt->fetchColumn();
            redirect($role === 'landlord' ? 'landlord.php' : ($role === 'admin' ? 'admin.php' : 'dashboard.php'));
        }
    }
}
$pageTitle = 'Sign in';
require dirname(__DIR__) . '/app/includes/header.php';
?>

<div class="wrap page-head">
  <div class="split">

    <div class="split__left">
      <p class="bts-eyebrow section__eyebrow">Welcome back</p>
      <h1 class="bts-display">Your next move starts here.</h1>
      <p class="section__lede">
        Track requests, deposits and check-in milestones in one place &mdash;
        and see exactly where your money is at every step.
      </p>
    </div>

    <div class="split__right">
      <div class="form-card">
        <h2 class="bts-display">Sign in</h2>

        <?php if ($errors): ?>
          <div class="flash flash-error" role="alert">
            <?php foreach ($errors as $error): ?>
              <div><?= e($error) ?></div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <form method="post" novalidate>
          <?= csrf_field() ?>

          <div class="form-row">
            <label for="email">Email address</label>
            <input id="email" type="email" name="email" autocomplete="email"
                   required value="<?= e($_POST['email'] ?? '') ?>"
                   <?= $errors ? 'aria-invalid="true"' : '' ?>>
          </div>

          <div class="form-row">
            <label for="password">Password</label>
            <input id="password" type="password" name="password"
                   autocomplete="current-password" required
                   <?= $errors ? 'aria-invalid="true"' : '' ?>>
          </div>

          <button class="btn btn--primary btn--block" type="submit">Sign in</button>
        </form>

        <p class="form-hint" style="margin-top:16px">
          New here? <a href="<?= e(url('register.php')) ?>">Create an account</a>.
        </p>
      </div>
    </div>

  </div>
</div>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
