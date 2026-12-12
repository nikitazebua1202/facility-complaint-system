<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

if (current_user($pdo)) {
    header('Location: index.php');
    exit;
}

$resetUserId = isset($_SESSION['reset_user_id']) ? (int) $_SESSION['reset_user_id'] : 0;
$verifiedAt = isset($_SESSION['reset_verified_at']) ? (int) $_SESSION['reset_verified_at'] : 0;

if ($resetUserId <= 0 || $verifiedAt <= 0 || (time() - $verifiedAt) > 900) {
    unset($_SESSION['reset_user_id'], $_SESSION['reset_verified_at']);
    header('Location: forgot_password.php');
    exit;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (strlen($newPassword) < 6) {
        $errors[] = 'New password must be at least 6 characters.';
    } elseif ($newPassword !== $confirmPassword) {
        $errors[] = 'Password confirmation does not match.';
    }

    if (empty($errors)) {
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        // The user chose this password themselves, so a pending "temporary password" flag is cleared too.
        $stmt = $pdo->prepare('UPDATE users SET password_hash = :password_hash, must_change_password = 0 WHERE id = :id');
        $stmt->execute([
            'password_hash' => $passwordHash,
            'id' => $resetUserId,
        ]);

        unset($_SESSION['reset_user_id'], $_SESSION['reset_verified_at']);
        header('Location: login.php?reset=1');
        exit;
    }
}

render_header('Reset Password', null, false);
?>
<div class="card" style="max-width: 440px; margin: 0 auto;">
  <div class="auth-logo-wrap">
    <img src="assets/logo_text_CampusOps.png" alt="CampusOps Logo">
  </div>

  <h2 style="margin-top: 0; text-align: center;">Create New Password</h2>
  <p style="font-size: 13px; color: #5b6d80; text-align: center; margin-top: -4px; margin-bottom: 16px;">
    Account verified. Please set your new password below.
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
      <label for="new_password">New Password (min. 6 characters) *</label>
      <input type="password" id="new_password" name="new_password" required>
    </div>

    <div class="form-group">
      <label for="confirm_password">Confirm New Password *</label>
      <input type="password" id="confirm_password" name="confirm_password" required>
    </div>

    <button type="submit">Reset Password</button>
    <a href="login.php" class="btn btn-secondary">Cancel</a>
  </form>
</div>
<?php
render_footer(false);