<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_login($pdo);
$errors = [];
$success = false;

$fullName = (string) $user['full_name'];
$phone = (string) ($user['phone'] ?? '');
$roleValue = (string) ($user['role'] ?? 'reporter');
$avatarPath = (string) ($user['avatar_path'] ?? '');

// ---- Change password (separate form on this page)
$pwErrors = [];
$pwSuccess = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmNewPassword = (string) ($_POST['confirm_new_password'] ?? '');
    $throttleKey = 'user' . (int) $user['id'];

    $hashStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
    $hashStmt->execute(['id' => (int) $user['id']]);
    $currentHash = (string) $hashStmt->fetchColumn();

    if ($currentPassword === '') {
        $pwErrors[] = 'Current password is required.';
    } elseif (throttle_blocked($pdo, 'pwchange', $throttleKey)) {
        $pwErrors[] = 'Too many failed attempts. Please wait 15 minutes and try again.';
    } elseif (!password_verify($currentPassword, $currentHash)) {
        throttle_fail($pdo, 'pwchange', $throttleKey);
        $pwErrors[] = 'Current password is incorrect.';
    }

    if (empty($pwErrors)) {
        if (strlen($newPassword) < 6) {
            $pwErrors[] = 'New password must be at least 6 characters.';
        } elseif ($newPassword !== $confirmNewPassword) {
            $pwErrors[] = 'Password confirmation does not match.';
        } elseif (hash_equals($currentPassword, $newPassword)) {
            $pwErrors[] = 'New password must be different from the current password.';
        }
    }

    if (empty($pwErrors)) {
        $pdo->prepare('UPDATE users SET password_hash = :h, must_change_password = 0 WHERE id = :id')
            ->execute(['h' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => (int) $user['id']]);
        throttle_clear($pdo, 'pwchange', $throttleKey);
        session_regenerate_id(true);
        $pwSuccess = true;
        $user['must_change_password'] = 0;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['change_password'])) {
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));

    if ($fullName === '') {
        $errors[] = 'Full name is required.';
    }

    $newAvatarRelPath = null;
    $hasUploadedAvatar = isset($_FILES['avatar']) && is_array($_FILES['avatar']) && (int) ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    if ($hasUploadedAvatar) {
        $fileErr = (int) $_FILES['avatar']['error'];
        $fileTmp = (string) ($_FILES['avatar']['tmp_name'] ?? '');
        $fileSize = (int) ($_FILES['avatar']['size'] ?? 0);

        if ($fileErr === UPLOAD_ERR_INI_SIZE || $fileErr === UPLOAD_ERR_FORM_SIZE) {
            $errors[] = 'Profile photo is larger than the server upload limit (' . ini_get('upload_max_filesize') . ').';
        } elseif ($fileErr !== UPLOAD_ERR_OK) {
            $errors[] = 'Failed to upload profile photo. Please try again.';
        } elseif ($fileSize > 5 * 1024 * 1024) {
            $errors[] = 'Profile photo must be 5 MB or smaller.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($fileTmp);

            $allowedMimes = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'image/gif'  => 'gif',
            ];

            if (!is_string($mime) || !isset($allowedMimes[$mime])) {
                $errors[] = 'Only JPG, PNG, WEBP, or GIF images are allowed.';
            } else {
                $uploadDir = __DIR__ . '/uploads/avatars';
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0775, true);
                }

                $ext = $allowedMimes[$mime];
                $fileName = 'avatar_' . (int) $user['id'] . '_' . time() . '_' . random_int(1000, 9999) . '.' . $ext;
                $targetFullPath = $uploadDir . '/' . $fileName;

                if (!is_dir($uploadDir) || !is_writable($uploadDir) || !move_uploaded_file($fileTmp, $targetFullPath)) {
                    error_log('[CampusOps] Avatar upload failed, check permissions of ' . $uploadDir);
                    $errors[] = 'Could not save uploaded photo to server.';
                } else {
                    $newAvatarRelPath = 'uploads/avatars/' . $fileName;
                }
            }
        }
    }

    if (empty($errors)) {
        $setClauses = [
            'full_name = :full_name',
            'phone = :phone',
        ];
        $params = [
            'id'        => (int) $user['id'],
            'full_name' => $fullName,
            'phone'     => $phone !== '' ? $phone : null,
        ];

        if ($newAvatarRelPath !== null) {
            $setClauses[] = 'avatar_path = :avatar_path';
            $params['avatar_path'] = $newAvatarRelPath;
        }

        $oldAvatar = (string) ($user['avatar_path'] ?? '');
        $sql = 'UPDATE users SET ' . implode(', ', $setClauses) . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        if ($newAvatarRelPath !== null && $oldAvatar !== '' && str_starts_with($oldAvatar, 'uploads/avatars/')) {
            $oldFull = __DIR__ . '/' . $oldAvatar;
            if (is_file($oldFull)) {
                @unlink($oldFull);
            }
        }

        $success = true;
        $user = require_login($pdo);
        $roleValue = (string) ($user['role'] ?? 'reporter');
        $avatarPath = (string) ($user['avatar_path'] ?? '');
    }
}

// Temporary password set by Facilities Staff: the change-password modal is shown and cannot be dismissed.
$forcePwChange = must_change_password($user);

$initials = '';
$nameParts = preg_split('/\s+/', trim($fullName)) ?: [];
foreach (array_slice($nameParts, 0, 2) as $part) {
    $initials .= strtoupper(mb_substr($part, 0, 1));
}
if ($initials === '') {
    $initials = 'U';
}

render_header('My Profile', null, false);
?>
<style>
  .profile-avatar-section {
    display: flex;
    flex-direction: column;
    align-items: center;
    margin-bottom: 20px;
  }
  .profile-avatar-circle {
    position: relative;
    width: 128px;
    height: 128px;
    border-radius: 50%;
    border: 3px solid #173f66;
    background: #e8eff6;
    color: #173f66;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    font-size: 34px;
    font-weight: 700;
    cursor: pointer;
    box-shadow: 0 3px 10px rgba(23, 63, 102, 0.12);
    transition: border-color 0.2s ease, transform 0.2s ease;
  }
  .profile-avatar-circle:hover {
    border-color: #f27c24;
  }
  .profile-avatar-circle img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
  }
  .avatar-hover-overlay {
    position: absolute;
    inset: 0;
    background: rgba(23, 63, 102, 0.72);
    color: #ffffff;
    font-size: 12px;
    font-weight: 600;
    display: flex;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 8px;
    opacity: 0;
    transition: opacity 0.2s ease;
  }
  .profile-avatar-circle:hover .avatar-hover-overlay {
    opacity: 1;
  }
  .avatar-hint {
    font-size: 12px;
    color: #5b6d80;
    margin-top: 8px;
    text-align: center;
  }
</style>

<div class="card" style="max-width: 560px; margin: 0 auto;">
  <div style="display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; margin-bottom: 14px;">
    <div><a href="index.php" class="btn btn-secondary" style="padding: 6px 14px;">&larr; Back</a></div>
    <h2 style="margin: 0; text-align: center;">User Profile</h2>
    <div></div>
  </div>

  <?php if ($success): ?>
    <div class="alert-success">Profile updated successfully.</div>
  <?php endif; ?>

  <?php if ($pwSuccess): ?>
    <div class="alert-success">Password updated successfully. Use your new password the next time you log in.</div>
  <?php endif; ?>

  <?php if ($forcePwChange): ?>
    <div class="alert-error">Your account was created by Facilities Staff with a temporary password. Please set your own password to continue.</div>
  <?php endif; ?>

  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="POST" action="" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="profile-avatar-section">
      <div class="profile-avatar-circle" id="avatarCircleBtn" title="Click to change profile photo">
        <?php if ($avatarPath !== '' && is_file(__DIR__ . '/' . $avatarPath)): ?>
          <img id="avatarPreviewImg" src="<?= htmlspecialchars($avatarPath, ENT_QUOTES, 'UTF-8') ?>" alt="Profile Photo">
        <?php else: ?>
          <span id="avatarInitials"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></span>
          <img id="avatarPreviewImg" src="" alt="Profile Photo" style="display: none;">
        <?php endif; ?>
        <div class="avatar-hover-overlay">Change Photo</div>
      </div>

      <input type="file" id="avatarFileInput" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif" style="display: none;">
      <div class="avatar-hint" id="selectedPhotoLabel">Click photo to choose from device or camera</div>
    </div>

    <div class="form-group">
      <label>Email</label>
      <input type="text" value="<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>" disabled>
    </div>

    <?php if (!is_reporter_role($roleValue)): ?>
      <?php // Reporters: no Role field (everyone who registers is a Reporter); the sidebar badge still shows it. ?>
      <div class="form-group">
        <label for="role">Role</label>
        <input type="text" id="role" value="<?= htmlspecialchars(role_label($roleValue), ENT_QUOTES, 'UTF-8') ?>" disabled>
      </div>
    <?php endif; ?>

    <div class="form-group">
      <label for="full_name">Full Name *</label>
      <input type="text" id="full_name" name="full_name" value="<?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?>" required>
    </div>

    <div class="form-group">
      <label for="phone">Phone / WhatsApp</label>
      <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>">
    </div>

    <div style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 18px;">
      <button type="submit">Save Changes</button>
      <button type="button" class="btn btn-secondary" id="openPwModal">Change Password</button>
      <a href="logout.php" class="btn btn-secondary">Logout</a>
    </div>
  </form>
</div>

<style>
  .pw-modal-backdrop {
    position: fixed; inset: 0; z-index: 1000;
    background: rgba(21, 34, 50, 0.55);
    display: none; align-items: center; justify-content: center; padding: 16px;
  }
  .pw-modal-backdrop.open { display: flex; }
  .pw-modal {
    background: #ffffff; border-radius: 14px; width: 100%; max-width: 440px;
    padding: 22px 24px; box-shadow: 0 12px 40px rgba(21, 34, 50, 0.3);
    max-height: 92vh; overflow-y: auto;
  }
  .pw-modal-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; }
  .pw-modal-head h3 { margin: 0; }
  .pw-modal-close { background: none; border: none; font-size: 24px; line-height: 1; cursor: pointer; color: #5b6d80; padding: 0 4px; width: auto; }
</style>

<div class="pw-modal-backdrop <?= (!empty($pwErrors) || $forcePwChange) ? 'open' : '' ?>" id="pwModalBackdrop" role="dialog" aria-modal="true" aria-labelledby="pwModalTitle" data-forced="<?= $forcePwChange ? '1' : '0' ?>">
  <div class="pw-modal">
    <div class="pw-modal-head">
      <h3 id="pwModalTitle"><?= $forcePwChange ? 'Set Your Own Password' : 'Change Password' ?></h3>
      <?php if (!$forcePwChange): ?>
        <button type="button" class="pw-modal-close" id="closePwModal" aria-label="Close">&times;</button>
      <?php endif; ?>
    </div>

    <?php if ($forcePwChange): ?>
      <div style="font-size: 13px; color: #5b6d80; margin-bottom: 12px;">
        Enter the temporary password you received from Facilities Staff, then choose a new password.
      </div>
    <?php endif; ?>

    <?php if (!empty($pwErrors)): ?>
      <div class="alert-error">
        <?php foreach ($pwErrors as $error): ?>
          <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <form method="POST" action="profile.php" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="change_password" value="1">

      <div class="form-group">
        <label for="current_password"><?= $forcePwChange ? 'Temporary Password *' : 'Current Password *' ?></label>
        <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
      </div>

      <div class="form-group">
        <label for="new_password">New Password (min. 6 characters) *</label>
        <input type="password" id="new_password" name="new_password" autocomplete="new-password" required>
      </div>

      <div class="form-group">
        <label for="confirm_new_password">Confirm New Password *</label>
        <input type="password" id="confirm_new_password" name="confirm_new_password" autocomplete="new-password" required>
      </div>

      <div style="display: flex; gap: 8px; margin-top: 16px;">
        <button type="submit">Update Password</button>
        <?php if ($forcePwChange): ?>
          <a href="logout.php" class="btn btn-secondary">Logout</a>
        <?php else: ?>
          <button type="button" class="btn btn-secondary" id="cancelPwModal">Cancel</button>
        <?php endif; ?>
      </div>
    </form>
  </div>
</div>

<script>
  (function () {
    var backdrop = document.getElementById('pwModalBackdrop');
    var openBtn = document.getElementById('openPwModal');
    var forced = backdrop.getAttribute('data-forced') === '1';
    function openModal() { backdrop.classList.add('open'); var f = document.getElementById('current_password'); if (f) f.focus(); }
    function closeModal() { if (!forced) backdrop.classList.remove('open'); }
    openBtn.addEventListener('click', openModal);
    var closeBtn = document.getElementById('closePwModal');
    var cancelBtn = document.getElementById('cancelPwModal');
    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
    backdrop.addEventListener('click', function (e) { if (e.target === backdrop) closeModal(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });
  })();
</script>

<script>
  (function () {
    const circleBtn = document.getElementById('avatarCircleBtn');
    const fileInput = document.getElementById('avatarFileInput');
    const previewImg = document.getElementById('avatarPreviewImg');
    const initialsSpan = document.getElementById('avatarInitials');
    const labelEl = document.getElementById('selectedPhotoLabel');

    if (circleBtn && fileInput) {
      circleBtn.addEventListener('click', function () {
        fileInput.click();
      });

      fileInput.addEventListener('change', function () {
        const file = fileInput.files && fileInput.files[0];
        if (!file) return;

        const reader = new FileReader();
        reader.onload = function (e) {
          if (previewImg && e.target && typeof e.target.result === 'string') {
            previewImg.src = e.target.result;
            previewImg.style.display = 'block';
          }
          if (initialsSpan) {
            initialsSpan.style.display = 'none';
          }
          if (labelEl) {
            labelEl.textContent = 'Selected: ' + file.name + ' (click "Save Changes" to apply)';
          }
        };
        reader.readAsDataURL(file);
      });
    }
  })();
</script>
<?php
render_footer(false);