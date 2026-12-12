<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$existingUser = current_user($pdo);
if ($existingUser) {
    header('Location: index.php');
    exit;
}

$errors = [];
$fullName = '';
$email = '';
$phone = '';

// Everyone who registers becomes a Reporter (no role to choose).
// Facilities Staff and Field Technician accounts are created by Facilities Staff in Manage users.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
    $phone = trim((string) ($_POST['phone'] ?? ''));

    if ($fullName === '') {
        $errors[] = 'Full name is required.';
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (strlen($password) < 6) {
        $errors[] = 'Password must be at least 6 characters.';
    }
    if ($password !== $confirmPassword) {
        $errors[] = 'Password confirmation does not match.';
    }

    if (empty($errors)) {
        $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $checkStmt->execute(['email' => $email]);
        if ($checkStmt->fetch()) {
            $errors[] = 'Email is already registered.';
        }
    }

    if (empty($errors)) {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $insertStmt = $pdo->prepare(
            'INSERT INTO users (full_name, email, password_hash, role, phone)
             VALUES (:full_name, :email, :password_hash, :role, :phone)'
        );
        try {
            $insertStmt->execute([
                'full_name' => $fullName,
                'email' => $email,
                'password_hash' => $passwordHash,
                'role' => 'reporter',
                'phone' => $phone !== '' ? $phone : null,
            ]);
            header('Location: login.php?registered=1');
            exit;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                $errors[] = 'Email is already registered.';
            } else {
                error_log('[CampusOps] register failed: ' . $e->getMessage());
                $errors[] = 'Registration failed. Please try again later.';
            }
        }
    }
}

render_header('Register', null, false);
?>
<div class="card" style="max-width: 520px; margin: 0 auto;">
  <div class="auth-logo-wrap">
    <img src="assets/logo_text_CampusOps.png" alt="CampusOps Logo">
  </div>

  <h2 style="margin-top: 0; text-align: center;">Account Registration</h2>
  <p style="margin: -6px 0 16px; text-align: center; font-size: 13px; color: #5b6d80;">
    For students, lecturers and campus staff. Your account is registered as a <strong>Reporter</strong>.
  </p>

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
      <label for="full_name">Full Name *</label>
      <input type="text" id="full_name" name="full_name" value="<?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <div class="form-group">
      <label for="email">Email *</label>
      <input type="email" id="email" name="email" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <div class="form-group">
      <label for="phone">Phone / WhatsApp</label>
      <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>">
    </div>

    <div class="form-group">
      <label for="password">Password (min. 6 characters) *</label>
      <input type="password" id="password" name="password" required>
    </div>

    <div class="form-group">
      <label for="confirm_password">Confirm Password *</label>
      <input type="password" id="confirm_password" name="confirm_password" required>
    </div>

    <button type="submit">Register</button>
    <a href="login.php" class="btn btn-secondary">Already have an account? Login</a>
  </form>
</div>
<?php
render_footer();