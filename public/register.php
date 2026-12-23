<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/includes/bootstrap.php';
if ($signedIn = current_user()) { redirect($signedIn['role'] === 'landlord' ? 'landlord.php' : ($signedIn['role'] === 'admin' ? 'admin.php' : 'dashboard.php')); }
$defaultRole = ($_GET['role'] ?? '') === 'landlord' ? 'landlord' : 'student';
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $role = in_array($_POST['role'] ?? '', ['student', 'landlord'], true) ? $_POST['role'] : 'student';
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $studentNumber = trim((string) ($_POST['student_number'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    if ($firstName === '' || $lastName === '') $errors[] = 'Enter your first and last name.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';
    if (!preg_match('/^[0-9+ ()-]{9,20}$/', $phone)) $errors[] = 'Enter a valid contact number.';
    if ($role === 'student' && $studentNumber === '') $errors[] = 'Enter your student number.';
    if ($message = validate_password($password)) $errors[] = $message;
    if (!isset($_POST['terms'])) $errors[] = 'Confirm that you accept the prototype terms and privacy notice.';
    if (!$errors) {
        try {
            $stmt = db()->prepare('INSERT INTO users (role, first_name, last_name, email, phone, student_number, password_hash, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, "active", NOW())');
            $stmt->execute([$role, $firstName, $lastName, $email, $phone, $role === 'student' ? $studentNumber : null, password_hash($password, PASSWORD_DEFAULT)]);
            $id = (int) db()->lastInsertId();
            session_regenerate_id(true); $_SESSION['user_id'] = $id; audit('user.register', 'user', $id, ['role' => $role]);
            flash('success', 'Your account has been created.');
            redirect($role === 'landlord' ? 'landlord.php' : 'dashboard.php');
        } catch (PDOException $exception) {
            $errors[] = $exception->getCode() === '23000' ? 'An account already uses that email address.' : 'Registration could not be completed.';
        }
    }
    $defaultRole = $role;
}
$pageTitle = 'Create account';
require dirname(__DIR__) . '/app/includes/header.php';
?>

<div class="wrap page-head">
  <div class="split">

    <div class="split__left">
      <p class="bts-eyebrow section__eyebrow">Join BeyondTheStay</p>
      <h1 class="bts-display">One account. A clearer accommodation journey.</h1>
      <p class="section__lede">
        Students search, request and pay a protected deposit. Landlords publish
        verified homes and see a deposit is secured before handing over keys.
      </p>
    </div>

    <div class="split__right">
      <div class="form-card">
        <h2 class="bts-display">Create your account</h2>

        <?php if ($errors): ?>
          <div class="flash flash-error" role="alert">
            <?php foreach ($errors as $error): ?>
              <div><?= e($error) ?></div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <form method="post" novalidate>
          <?= csrf_field() ?>

          <fieldset>
            <legend>I am joining as</legend>
            <label class="check">
              <input type="radio" name="role" value="student"
                     <?= $defaultRole === 'student' ? 'checked' : '' ?>>
              A student looking for a home
            </label>
            <label class="check">
              <input type="radio" name="role" value="landlord"
                     <?= $defaultRole === 'landlord' ? 'checked' : '' ?>>
              A landlord with a property to let
            </label>
          </fieldset>

          <div class="form-row">
            <label for="first_name">First name</label>
            <input id="first_name" name="first_name" required
                   autocomplete="given-name" value="<?= e($_POST['first_name'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label for="last_name">Last name</label>
            <input id="last_name" name="last_name" required
                   autocomplete="family-name" value="<?= e($_POST['last_name'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label for="email">Email address</label>
            <input id="email" type="email" name="email" required
                   autocomplete="email" value="<?= e($_POST['email'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label for="phone">Contact number</label>
            <input id="phone" name="phone" required inputmode="tel"
                   autocomplete="tel" value="<?= e($_POST['phone'] ?? '') ?>">
          </div>

          <div class="form-row student-only">
            <label for="student_number">Student number</label>
            <input id="student_number" name="student_number"
                   value="<?= e($_POST['student_number'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label for="password">Password</label>
            <input id="password" type="password" name="password" required
                   autocomplete="new-password" aria-describedby="password-help">
            <span class="form-hint" id="password-help">
              At least 10 characters, with an upper case letter, a lower case
              letter and a number.
            </span>
          </div>

          <label class="check">
            <input type="checkbox" name="terms" value="1" required>
            I accept the terms and the privacy notice.
          </label>

          <button class="btn btn--primary btn--block" type="submit"
                  style="margin-top:20px">Create account</button>
        </form>

        <p class="form-hint" style="margin-top:16px">
          Already have an account? <a href="<?= e(url('login.php')) ?>">Sign in</a>.
        </p>
      </div>
    </div>

  </div>
</div>

<?php require dirname(__DIR__) . '/app/includes/footer.php'; ?>
