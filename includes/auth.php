<?php
declare(strict_types=1);

/*
 * Shared bootstrap for every page: secure session, security headers,
 * CSRF protection for all POST requests, and role helpers.
 * Requires config/db.php to be loaded first (for APP_ENV constants).
 */

// ---------------------------------------------------------------- session
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

// ---------------------------------------------------------------- roles
// Everyone who registers is a Reporter (BPD V: students, lecturers and campus staff are one Reporter role).
const REPORTER_ROLES = ['reporter'];
// Facilities Staff is the single administrator role (BPD V: "Admin (Staff Role)").
const CONSOLE_ROLES = ['facilities_staff'];

/** Display names of the three roles (sidebar badge, Profile, Manage users, ticket timeline). */
const ROLE_LABELS = [
    'reporter'         => 'Reporter',
    'facilities_staff' => 'Facilities Staff',
    'field_technician' => 'Field Technician',
];

function role_label(string $role): string
{
    return ROLE_LABELS[$role] ?? ucwords(str_replace('_', ' ', $role));
}

function is_reporter_role(string $role): bool
{
    return in_array($role, REPORTER_ROLES, true);
}

/** Facilities Staff: Facilities Console (review, assign, update), technician monitoring and Manage users. */
function is_console_role(string $role): bool
{
    return in_array($role, CONSOLE_ROLES, true);
}

/** Ticket categories (single source of truth for the form and for validation). */
function ticket_categories(): array
{
    return [
        'General',
        'Electrical',
        'HVAC / AC',
        'Plumbing',
        'Furniture',
        'IT / Network',
        'Civil / Building',
        'Cleaning',
        'Safety & Security',
    ];
}

/** Only real Field Technician accounts may be assigned to a ticket. */
function is_technician_id(PDO $pdo, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    $stmt = $pdo->prepare("SELECT 1 FROM users WHERE id = :id AND role = 'field_technician' LIMIT 1");
    $stmt->execute(['id' => $userId]);
    return (bool) $stmt->fetchColumn();
}

/**
 * True once Facilities Staff has saved the Valid / Invalid decision.
 * After that the decision cannot change; an Invalid ticket is fully locked.
 */
function ticket_review_locked(array $ticket): bool
{
    return $ticket['is_valid_report'] !== null && (string) ($ticket['status'] ?? '') !== 'Open';
}

/** Soft-delete by the reporter is allowed while the ticket is Open or In Review. */
function ticket_is_deletable(array $ticket): bool
{
    return empty($ticket['deleted_at'])
        && in_array((string) ($ticket['status'] ?? ''), ['Open', 'In Review'], true);
}

// ---------------------------------------------------------------- CSRF
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function http_error_page(int $code, string $title, string $message, string $backHref = 'index.php'): never
{
    http_response_code($code);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' — CampusOps</title></head>'
        . '<body style="font-family:Segoe UI,Arial,sans-serif;background:#f5f7fa;color:#152232;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;">'
        . '<div style="background:#fff;border:1px solid #dce3eb;border-radius:12px;padding:28px 32px;max-width:460px;">'
        . '<h2 style="margin:0 0 10px;color:#173f66;">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2>'
        . '<p style="line-height:1.55;color:#5b6d80;">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<a href="' . htmlspecialchars($backHref, ENT_QUOTES, 'UTF-8') . '" style="color:#173f66;font-weight:600;">&larr; Go back</a>'
        . '</div></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // PHP drops the whole body when it exceeds post_max_size -> $_POST and $_FILES are empty.
    if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        http_error_page(
            413,
            'Upload too large',
            'The files you sent are larger than the server allows (limit: ' . ini_get('post_max_size')
            . '). Please choose smaller photos/video and try again.',
            $_SERVER['HTTP_REFERER'] ?? 'index.php'
        );
    }

    $sent = (string) ($_POST['csrf_token'] ?? '');
    $known = (string) ($_SESSION['csrf_token'] ?? '');
    if ($known === '' || $sent === '' || !hash_equals($known, $sent)) {
        http_error_page(
            419,
            'Session expired',
            'Your form session has expired or is invalid. Please go back, refresh the page, and try again.',
            $_SERVER['HTTP_REFERER'] ?? 'login.php'
        );
    }
}

// ---------------------------------------------------------------- brute-force throttle
function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/** True when this identifier already failed too many times recently. Fails open if the table is missing. */
function throttle_blocked(PDO $pdo, string $action, string $identifier, int $max = 5, int $windowSeconds = 900): bool
{
    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM auth_attempts
             WHERE action = :a AND identifier = :i AND ip = :ip
               AND created_at > (NOW() - INTERVAL ' . (int) $windowSeconds . ' SECOND)'
        );
        $stmt->execute(['a' => $action, 'i' => strtolower($identifier), 'ip' => client_ip()]);
        return (int) $stmt->fetchColumn() >= $max;
    } catch (PDOException $e) {
        error_log('[CampusOps] throttle check failed: ' . $e->getMessage());
        return false;
    }
}

function throttle_fail(PDO $pdo, string $action, string $identifier): void
{
    try {
        $pdo->prepare('INSERT INTO auth_attempts (action, identifier, ip) VALUES (:a, :i, :ip)')
            ->execute(['a' => $action, 'i' => strtolower($identifier), 'ip' => client_ip()]);
        // Opportunistic cleanup keeps the table tiny.
        if (random_int(1, 50) === 1) {
            $pdo->exec('DELETE FROM auth_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)');
        }
    } catch (PDOException $e) {
        error_log('[CampusOps] throttle record failed: ' . $e->getMessage());
    }
}

function throttle_clear(PDO $pdo, string $action, string $identifier): void
{
    try {
        $pdo->prepare('DELETE FROM auth_attempts WHERE action = :a AND identifier = :i AND ip = :ip')
            ->execute(['a' => $action, 'i' => strtolower($identifier), 'ip' => client_ip()]);
    } catch (PDOException $e) {
        error_log('[CampusOps] throttle clear failed: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------- current user
function current_user(PDO $pdo): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, role, phone, avatar_path, must_change_password, created_at
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => (int) $_SESSION['user_id']]);
    } catch (PDOException $e) {
        // Database not migrated yet (column missing): keep the site usable.
        error_log('[CampusOps] users.must_change_password missing, run: php database/migrate.php');
        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, role, phone, avatar_path, 0 AS must_change_password, created_at
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => (int) $_SESSION['user_id']]);
    }
    $user = $stmt->fetch();

    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }

    return $user;
}

function require_login(PDO $pdo, string $redirectTo = 'login.php'): array
{
    $user = current_user($pdo);
    if (!$user) {
        header('Location: ' . $redirectTo);
        exit;
    }

    // Accounts created by Facilities Staff start with a temporary password:
    // until it is changed, every page except Profile redirects there.
    if (must_change_password($user) && basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'profile.php') {
        header('Location: profile.php');
        exit;
    }

    return $user;
}

function must_change_password(array $user): bool
{
    return (int) ($user['must_change_password'] ?? 0) === 1;
}

function has_role(array $user, array $allowedRoles): bool
{
    return in_array($user['role'] ?? '', $allowedRoles, true);
}

require_once __DIR__ . '/tickets.php';