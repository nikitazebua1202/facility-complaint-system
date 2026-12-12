<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_login($pdo);
if (!is_console_role((string) ($user['role'] ?? ''))) {
    header('Location: index.php');
    exit;
}

$roleLabels = ROLE_LABELS;

$errors = [];
$success = '';

// ---- Add user (Facilities Staff creates staff accounts with a temporary password)
$addErrors = [];
$addSuccess = '';
$newName = '';
$newEmail = '';
$newPhone = '';
$newRole = 'field_technician';
$createdTempPassword = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_user'])) {
    $newName = trim((string) ($_POST['full_name'] ?? ''));
    $newEmail = trim((string) ($_POST['email'] ?? ''));
    $newPhone = trim((string) ($_POST['phone'] ?? ''));
    $newRole = (string) ($_POST['role'] ?? '');
    $tempPassword = (string) ($_POST['temp_password'] ?? '');

    if ($newName === '') {
        $addErrors[] = 'Full name is required.';
    }
    if ($newEmail === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        $addErrors[] = 'Please enter a valid email address.';
    }
    if (!array_key_exists($newRole, $roleLabels)) {
        $addErrors[] = 'Please select a role.';
    }
    if (strlen($tempPassword) < 6) {
        $addErrors[] = 'Temporary password must be at least 6 characters.';
    }

    if (empty($addErrors)) {
        $chk = $pdo->prepare('SELECT 1 FROM users WHERE email = :email LIMIT 1');
        $chk->execute(['email' => $newEmail]);
        if ($chk->fetchColumn()) {
            $addErrors[] = 'Email is already registered.';
        }
    }

    if (empty($addErrors)) {
        try {
            $pdo->prepare(
                'INSERT INTO users (full_name, email, password_hash, role, phone, must_change_password)
                 VALUES (:full_name, :email, :password_hash, :role, :phone, 1)'
            )->execute([
                'full_name'     => $newName,
                'email'         => $newEmail,
                'password_hash' => password_hash($tempPassword, PASSWORD_DEFAULT),
                'role'          => $newRole,
                'phone'         => $newPhone !== '' ? $newPhone : null,
            ]);
            $addSuccess = $roleLabels[$newRole] . ' account created for ' . $newName . ' (' . $newEmail . ').';
            $createdTempPassword = $tempPassword;
            $newName = $newEmail = $newPhone = '';
            $newRole = 'field_technician';
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                $addErrors[] = 'Email is already registered.';
            } elseif (($e->errorInfo[1] ?? 0) === 1054) {
                error_log('[CampusOps] add user failed, run: php database/migrate.php');
                $addErrors[] = 'Database needs an update. Run "php database/migrate.php" and try again.';
            } else {
                error_log('[CampusOps] add user failed: ' . $e->getMessage());
                $addErrors[] = 'Could not create the account. Please try again later.';
            }
        }
    }
}

// ---- Change role of an existing user
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_role'])) {
    $targetId = (int) ($_POST['user_id'] ?? 0);
    $changeRole = (string) ($_POST['role'] ?? '');

    if ($targetId <= 0 || !array_key_exists($changeRole, $roleLabels)) {
        $errors[] = 'Invalid user or role.';
    } elseif ($targetId === (int) $user['id']) {
        $errors[] = 'You cannot change your own role. Ask another Facilities Staff member.';
    } else {
        $chk = $pdo->prepare('SELECT full_name FROM users WHERE id = :id');
        $chk->execute(['id' => $targetId]);
        $targetName = $chk->fetchColumn();
        if ($targetName === false) {
            $errors[] = 'User not found.';
        } else {
            $pdo->prepare('UPDATE users SET role = :r WHERE id = :id')->execute(['r' => $changeRole, 'id' => $targetId]);
            $success = 'Role of ' . $targetName . ' changed to ' . $roleLabels[$changeRole] . '.';
        }
    }
}

try {
    $users = $pdo->query(
        'SELECT u.id, u.full_name, u.email, u.role, u.must_change_password, u.created_at,
                (SELECT COUNT(*) FROM tickets t WHERE t.reporter_id = u.id) AS ticket_count
         FROM users u
         ORDER BY u.created_at DESC, u.id DESC'
    )->fetchAll();
} catch (PDOException $e) {
    // Column missing until "php database/migrate.php" is run.
    $users = $pdo->query(
        'SELECT u.id, u.full_name, u.email, u.role, 0 AS must_change_password, u.created_at,
                (SELECT COUNT(*) FROM tickets t WHERE t.reporter_id = u.id) AS ticket_count
         FROM users u
         ORDER BY u.created_at DESC, u.id DESC'
    )->fetchAll();
}

$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

render_header('Manage Users', $user, true, 'users');
?>
<div class="card">
  <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap;">
    <div>
      <h2 style="margin-top: 0; margin-bottom: 4px;">Add User</h2>
      <div style="font-size: 13px; color: #5b6d80; margin-bottom: 14px;">
        Create accounts for Facilities Staff and Field Technicians. The user must replace the temporary password the first time they log in.
      </div>
    </div>
  </div>

  <?php if ($addSuccess !== ''): ?>
    <div class="alert-success">
      <div><?= $h($addSuccess) ?></div>
      <div style="margin-top: 6px;">
        Temporary password: <code style="font-size: 14px; font-weight: 700; background: #ffffff; padding: 2px 8px; border-radius: 6px; user-select: all;"><?= $h($createdTempPassword) ?></code>
      </div>
      <div style="font-size: 12px; margin-top: 4px;">Give it to the user privately. It is shown only once.</div>
    </div>
  <?php endif; ?>
  <?php if (!empty($addErrors)): ?>
    <div class="alert-error">
      <?php foreach ($addErrors as $e): ?>
        <div><?= $h($e) ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <form method="POST" action="admin_users.php" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="add_user" value="1">
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 0 14px;">
      <div class="form-group">
        <label for="new_full_name">Full Name *</label>
        <input type="text" id="new_full_name" name="full_name" value="<?= $h($newName) ?>" required>
      </div>
      <div class="form-group">
        <label for="new_email">Email *</label>
        <input type="email" id="new_email" name="email" value="<?= $h($newEmail) ?>" required>
      </div>
      <div class="form-group">
        <label for="new_phone">Phone / WhatsApp</label>
        <input type="text" id="new_phone" name="phone" value="<?= $h($newPhone) ?>">
      </div>
      <div class="form-group">
        <label for="new_role">Role *</label>
        <select id="new_role" name="role" required>
          <?php foreach ($roleLabels as $rKey => $rLabel): ?>
            <option value="<?= $h($rKey) ?>" <?= $newRole === $rKey ? 'selected' : '' ?>><?= $h($rLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label for="temp_password">Temporary Password (min. 6 characters) *</label>
        <div style="display: flex; gap: 6px;">
          <input type="text" id="temp_password" name="temp_password" minlength="6" required style="flex: 1;" autocomplete="new-password">
          <button type="button" class="btn btn-secondary" id="genTempPw" style="width: auto; padding: 6px 12px; font-size: 12.5px; white-space: nowrap;">Generate</button>
        </div>
      </div>
    </div>
    <button type="submit" style="margin-top: 6px;">Create Account</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top: 0;">Manage Users</h2>
  <div style="font-size: 13px; color: #5b6d80; margin-bottom: 14px;">
    Change the role of an existing account. You cannot change your own role.
  </div>

  <?php if ($success !== ''): ?>
    <div class="alert-success"><?= $h($success) ?></div>
  <?php endif; ?>
  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $e): ?>
        <div><?= $h($e) ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div style="overflow-x: auto;">
    <table style="width: 100%; border-collapse: collapse; font-size: 13.5px;">
      <thead>
        <tr style="text-align: left; border-bottom: 2px solid #dce3eb; color: #5b6d80; font-size: 12px; text-transform: uppercase;">
          <th style="padding: 8px;">Name</th>
          <th style="padding: 8px;">Email</th>
          <th style="padding: 8px;">Reports</th>
          <th style="padding: 8px;">Role</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($users as $u): ?>
          <tr style="border-bottom: 1px solid #eef2f6;">
            <td style="padding: 8px;">
              <?= $h((string) $u['full_name']) ?>
              <?php if ((int) $u['must_change_password'] === 1): ?>
                <span class="badge badge-orange" style="margin-left: 4px;" title="Has not replaced the temporary password yet">Temp password</span>
              <?php endif; ?>
            </td>
            <td style="padding: 8px;"><?= $h((string) $u['email']) ?></td>
            <td style="padding: 8px;"><?= (int) $u['ticket_count'] ?></td>
            <td style="padding: 8px;">
              <?php if ((int) $u['id'] === (int) $user['id']): ?>
                <span class="badge">Facilities Staff (you)</span>
              <?php else: ?>
                <form method="POST" action="admin_users.php" style="display: flex; gap: 6px; margin: 0;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="change_role" value="1">
                  <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                  <select name="role" aria-label="Role for <?= $h((string) $u['full_name']) ?>" style="min-width: 160px;">
                    <?php foreach ($roleLabels as $rKey => $rLabel): ?>
                      <option value="<?= $h($rKey) ?>" <?= $u['role'] === $rKey ? 'selected' : '' ?>><?= $h($rLabel) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button type="submit" style="padding: 6px 12px; font-size: 12.5px;">Save</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
  (function () {
    var btn = document.getElementById('genTempPw');
    var field = document.getElementById('temp_password');
    if (!btn || !field) return;
    btn.addEventListener('click', function () {
      // No look-alike characters (0/O, 1/l/I) so the password is easy to read out.
      var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
      var bytes = new Uint32Array(10);
      window.crypto.getRandomValues(bytes);
      var out = '';
      for (var i = 0; i < bytes.length; i++) out += chars[bytes[i] % chars.length];
      field.value = out;
      field.focus();
      field.select();
    });
  })();
</script>
<?php
render_footer(true);