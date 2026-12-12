<?php
declare(strict_types=1);

function render_header(string $title, ?array $user = null, bool $showNav = true, string $activeTab = 'console'): void
{
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $baseUrl = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    if ($baseUrl === '/' || $baseUrl === '\\') {
        $baseUrl = '';
    }

    $fullName = $user ? (string) ($user['full_name'] ?? 'User') : '';
    $roleName = $user ? (string) ($user['role'] ?? 'reporter') : '';
    $initials = '';
    if ($fullName !== '') {
        $parts = preg_split('/\s+/', trim($fullName)) ?: [];
        foreach (array_slice($parts, 0, 2) as $p) {
            $initials .= strtoupper(mb_substr($p, 0, 1));
        }
    }

    $isReporter = is_reporter_role($roleName);
    $isFacilities = ($roleName === 'facilities_staff');
    $isTechnician = ($roleName === 'field_technician');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $safeTitle ?> — CampusOps</title>
  <style>
    :root {
      --bg-page: #f5f7fa;
      --bg-card: #ffffff;
      --bg-subtle: #eef2f6;
      --text-main: #152232;
      --text-muted: #5b6d80;
      --border-light: #dce3eb;
      --brand-navy: #173f66;
      --brand-navy-hover: #0f2c48;
      --brand-navy-soft: #e8eff6;
      --brand-orange: #f27c24;
      --brand-orange-hover: #d96612;
      --brand-orange-soft: #fff2e7;
    }

    * { box-sizing: border-box; font-family: "Inter", "Segoe UI", Arial, sans-serif; }
    html, body {
      margin: 0;
      padding: 0;
      background: var(--bg-page);
      color: var(--text-main);
      height: 100%;
    }

    body.has-shell {
      overflow: hidden;
    }

    .app-shell {
      display: flex;
      height: 100vh;
      width: 100%;
      overflow: hidden;
    }

    .sidebar {
      width: 248px;
      height: 100vh;
      flex-shrink: 0;
      background: var(--bg-card);
      border-right: 1px solid var(--border-light);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      padding: 18px 14px;
      overflow-y: auto;
    }
    .sidebar-brand {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 4px 8px 16px;
      border-bottom: 1px solid var(--border-light);
      margin-bottom: 14px;
      text-decoration: none;
    }
    .sidebar-brand img {
      width: 36px;
      height: 36px;
      object-fit: contain;
      display: block;
      flex-shrink: 0;
    }
    .sidebar-brand-title {
      font-size: 16px;
      font-weight: 700;
      color: var(--brand-navy);
      line-height: 1.1;
    }
    .sidebar-brand-title span {
      color: var(--brand-orange);
    }
    .sidebar-brand-sub {
      font-size: 10px;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      color: var(--text-muted);
      margin-top: 2px;
    }

    .sidebar-section-label {
      font-size: 10px;
      font-weight: 700;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      color: var(--text-muted);
      padding: 6px 10px;
      margin-bottom: 4px;
    }
    .nav-list {
      display: flex;
      flex-direction: column;
      gap: 4px;
      margin-bottom: 16px;
    }
    .nav-item {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 9px 12px;
      border-radius: 8px;
      color: var(--text-main);
      text-decoration: none;
      font-size: 13.5px;
      font-weight: 500;
    }
    .nav-item:hover {
      background: var(--bg-subtle);
      color: var(--brand-navy);
    }
    .nav-item.active {
      background: var(--brand-navy-soft);
      color: var(--brand-navy);
      font-weight: 700;
      border-left: 3px solid var(--brand-orange);
    }


    .sidebar-footer {
      border-top: 1px solid var(--border-light);
      padding-top: 12px;
    }
    .user-chip {
      display: flex;
      align-items: center;
      gap: 10px;
      margin-bottom: 10px;
      min-width: 0;
    }
    .user-avatar {
      width: 36px;
      height: 36px;
      border-radius: 50%;
      background: var(--brand-navy);
      color: #fff;
      font-size: 12px;
      font-weight: 700;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      overflow: hidden;
      border: 1.5px solid #c5d6e8;
    }
    .user-avatar img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }
    .user-meta {
      min-width: 0;
      flex: 1;
    }
    .user-name {
      font-size: 13px;
      font-weight: 700;
      color: var(--text-main);
      line-height: 1.25;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .user-role {
      font-size: 11.5px;
      color: var(--text-muted);
      line-height: 1.25;
      margin-top: 2px;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .sidebar-actions {
      display: flex;
      gap: 8px;
      width: 100%;
    }
    .sidebar-actions a {
      flex: 1;
      text-align: center;
      padding: 6px 8px;
      font-size: 12px;
      border-radius: 6px;
      text-decoration: none;
      font-weight: 600;
      white-space: nowrap;
    }

    .main-area {
      flex: 1;
      min-width: 0;
      height: 100vh;
      overflow-y: auto;
      display: flex;
      flex-direction: column;
    }
    .topbar {
      position: sticky;
      top: 0;
      z-index: 10;
      background: var(--bg-card);
      border-bottom: 1px solid var(--border-light);
      padding: 12px 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      flex-wrap: wrap;
    }
    .topbar-meta {
      font-size: 11px;
      font-weight: 700;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      color: var(--text-muted);
    }
    .topbar-title {
      font-size: 15px;
      font-weight: 700;
      color: var(--brand-navy);
      margin-top: 2px;
    }

    .container {
      width: 100%;
      max-width: 1280px;
      margin: 0 auto;
      padding: 22px 24px 36px;
    }
    .container-auth {
      max-width: 1000px;
      margin: 28px auto;
      padding: 0 16px;
    }

    .card {
      background: var(--bg-card);
      border: 1px solid var(--border-light);
      border-radius: 10px;
      padding: 20px;
      box-shadow: 0 1px 2px rgba(23, 63, 102, 0.04);
      margin-bottom: 16px;
    }

    .form-group { margin-bottom: 14px; }
    label {
      display: block;
      font-size: 13px;
      font-weight: 600;
      color: var(--brand-navy);
      margin-bottom: 6px;
    }
    input, select, textarea {
      width: 100%;
      padding: 9px 12px;
      border: 1px solid #c9d4e0;
      border-radius: 8px;
      font-size: 14px;
      background: var(--bg-card);
      color: var(--text-main);
    }
    input:focus, select:focus, textarea:focus {
      outline: none;
      border-color: var(--brand-navy);
      box-shadow: 0 0 0 3px rgba(23, 63, 102, 0.12);
    }

    button, .btn {
      display: inline-block;
      background: var(--brand-navy);
      color: #ffffff;
      border: 1px solid var(--brand-navy);
      padding: 9px 15px;
      border-radius: 8px;
      cursor: pointer;
      font-size: 13.5px;
      font-weight: 600;
      text-decoration: none;
    }
    button:hover, .btn:hover {
      background: var(--brand-navy-hover);
      border-color: var(--brand-navy-hover);
    }

    .btn-accent {
      background: var(--brand-orange);
      border-color: var(--brand-orange);
      color: #ffffff;
    }
    .btn-accent:hover {
      background: var(--brand-orange-hover);
      border-color: var(--brand-orange-hover);
    }

    .btn-secondary {
      background: var(--bg-subtle);
      color: var(--brand-navy);
      border: 1px solid var(--border-light);
    }
    .btn-secondary:hover {
      background: var(--brand-navy-soft);
      color: var(--brand-navy);
    }

    .alert-error {
      background: var(--brand-orange-soft);
      color: var(--brand-orange-hover);
      border: 1px solid #fdba74;
      padding: 10px 14px;
      border-radius: 8px;
      margin-bottom: 14px;
      font-size: 13.5px;
      font-weight: 500;
    }
    .alert-success {
      background: var(--brand-navy-soft);
      color: var(--brand-navy);
      border: 1px solid #bad0e6;
      padding: 10px 14px;
      border-radius: 8px;
      margin-bottom: 14px;
      font-size: 13.5px;
      font-weight: 500;
    }

    .badge {
      display: inline-block;
      background: var(--brand-navy-soft);
      color: var(--brand-navy);
      border: 1px solid #c5d6e8;
      padding: 3px 9px;
      border-radius: 999px;
      font-size: 11.5px;
      font-weight: 600;
    }
    .badge-orange {
      background: var(--brand-orange-soft);
      color: var(--brand-orange-hover);
      border-color: #fdba74;
    }

    .auth-logo-wrap {
      display: flex;
      justify-content: center;
      align-items: center;
      margin-bottom: 14px;
    }
    .auth-logo-wrap img {
      max-width: 140px;
      height: auto;
      display: block;
    }

    @media (max-width: 860px) {
      html, body, body.has-shell { height: auto; overflow: auto; }
      .app-shell { flex-direction: column; height: auto; overflow: visible; }
      .sidebar { width: 100%; height: auto; overflow-y: visible; border-right: none; border-bottom: 1px solid var(--border-light); }
      .main-area { height: auto; overflow-y: visible; }
    }
  </style>
</head>
<body class="<?= ($showNav && $user) ? 'has-shell' : '' ?>">
<?php if ($showNav && $user): ?>
<div class="app-shell">
  <aside class="sidebar">
    <div>
      <a href="<?= $baseUrl ?>/index.php" class="sidebar-brand">
        <img src="<?= $baseUrl ?>/assets/logo_CampusOps.png" alt="CampusOps Logo">
        <div>
          <div class="sidebar-brand-title">Campus<span>Ops</span></div>
          <div class="sidebar-brand-sub">
            <?php if ($isReporter): ?>
              Service Portal
            <?php elseif ($isTechnician): ?>
              Technician Workspace
            <?php else: ?>
              Facilities Console
            <?php endif; ?>
          </div>
        </div>
      </a>

      <div class="sidebar-section-label">Workspace</div>
      <div class="nav-list">
        <?php if ($isReporter): ?>
          <a href="<?= $baseUrl ?>/index.php" class="nav-item <?= $activeTab === 'my' ? 'active' : '' ?>">
            <span>My requests</span>
          </a>
        <?php elseif ($isFacilities): ?>
          <a href="<?= $baseUrl ?>/index.php" class="nav-item <?= $activeTab === 'console' ? 'active' : '' ?>">
            <span>Facilities console</span>
          </a>
          <a href="<?= $baseUrl ?>/index.php?view=tech" class="nav-item <?= $activeTab === 'tech' ? 'active' : '' ?>">
            <span>Technician tasks</span>
          </a>
          <a href="<?= $baseUrl ?>/admin_users.php" class="nav-item <?= $activeTab === 'users' ? 'active' : '' ?>">
            <span>Manage users</span>
          </a>
        <?php elseif ($isTechnician): ?>
          <a href="<?= $baseUrl ?>/index.php" class="nav-item <?= $activeTab === 'tech' ? 'active' : '' ?>">
            <span>Technician tasks</span>
          </a>
        <?php endif; ?>
      </div>
    </div>

    <div class="sidebar-footer">
      <div class="user-chip">
        <div class="user-avatar">
          <?php if (!empty($user['avatar_path']) && is_file(__DIR__ . '/../public/' . $user['avatar_path'])): ?>
            <img src="<?= htmlspecialchars($baseUrl . '/' . $user['avatar_path'], ENT_QUOTES, 'UTF-8') ?>" alt="Avatar">
          <?php else: ?>
            <?= htmlspecialchars($initials !== '' ? $initials : 'U', ENT_QUOTES, 'UTF-8') ?>
          <?php endif; ?>
        </div>
        <div class="user-meta" title="<?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?>">
          <div class="user-name"><?= htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8') ?></div>
          <div class="user-role"><?= htmlspecialchars(role_label($roleName), ENT_QUOTES, 'UTF-8') ?></div>
        </div>
      </div>
      <div class="sidebar-actions">
        <a href="<?= $baseUrl ?>/profile.php" class="btn-secondary">Profile</a>
        <a href="<?= $baseUrl ?>/logout.php" class="btn-secondary">Logout</a>
      </div>
    </div>
  </aside>

  <div class="main-area">
    <header class="topbar">
      <div>
        <div class="topbar-meta">Campus Facilities Unit</div>
        <div class="topbar-title"><?= $safeTitle ?></div>
      </div>
    </header>
    <div class="container">
<?php else: ?>
<div class="container-auth">
<?php endif; ?>
    <?php
}

function render_footer(bool $withShell = false): void
{
    if ($withShell) {
        ?>
    </div>
  </div>
</div>
        <?php
    } else {
        ?>
</div>
        <?php
    }
    ?>
</body>
</html>
    <?php
}