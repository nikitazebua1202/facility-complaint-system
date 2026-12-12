<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

if (current_user($pdo)) {
    header('Location: index.php');
    exit;
}

$errors = [];
$email = '';
$registered = isset($_GET['registered']) && $_GET['registered'] === '1';
$resetSuccess = isset($_GET['reset']) && $_GET['reset'] === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($email === '' || $password === '') {
        $errors[] = 'Email and password are required.';
    } elseif (throttle_blocked($pdo, 'login', $email)) {
        $errors[] = 'Too many failed login attempts. Please wait 15 minutes and try again.';
    } else {
        $stmt = $pdo->prepare('SELECT id, password_hash FROM users WHERE email = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $userRow = $stmt->fetch();

        if (!$userRow || !password_verify($password, $userRow['password_hash'])) {
            throttle_fail($pdo, 'login', $email);
            $errors[] = 'Invalid email or password.';
        } else {
            throttle_clear($pdo, 'login', $email);
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $userRow['id'];
            header('Location: index.php');
            exit;
        }
    }
}

render_header('Login', null, false);
?>
<div class="card" style="max-width: 440px; margin: 0 auto;">
  <div class="auth-logo-wrap">
    <img src="assets/logo_text_CampusOps.png" alt="CampusOps Logo">
  </div>

  <h2 style="margin-top: 0; text-align: center;">Login</h2>

  <?php if ($registered): ?>
    <div class="alert-success">Registration successful! Please log in with your account.</div>
  <?php endif; ?>

  <?php if ($resetSuccess): ?>
    <div class="alert-success">Password reset successful! Please sign in with your new password.</div>
  <?php endif; ?>

  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="POST" action="">
    <?= csrf_field() ?>
    <div class="form-group">
      <label for="email">Email</label>
      <input type="email" id="email" name="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <div class="form-group">
      <label for="password">Password</label>
      <input type="password" id="password" name="password" required>
    </div>

    <div style="text-align: right; margin-top: -6px; margin-bottom: 14px;">
      <a href="forgot_password.php" style="font-size: 13px; color: #f27c24; font-weight: 600; text-decoration: none;">Forgot password?</a>
    </div>

    <button type="submit">Sign In</button>
    <a href="register.php" class="btn btn-secondary">Create Account</a>
  </form>
</div>
<?php
render_footer(false);