<?php
declare(strict_types=1);

/**
 * Wipe all application data EXCEPT Facilities Staff accounts (the administrator role) ("start from scratch").
 *
 *   php database/reset_data.php          -> dry run, only shows what would be deleted
 *   php database/reset_data.php --yes    -> really deletes
 *
 * Deleted: every ticket, attachment record, uploaded evidence file, login-attempt log,
 *          and every user who is not Facilities Staff (with their avatar files).
 * Kept:    all users whose role is 'facilities_staff' (and their avatars). Table structure is untouched.
 * Make a backup first:  mysqldump -u root --result-file=backup.sql campusops_db
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../config/db.php';

$confirm = in_array('--yes', $argv, true);
$count = fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();

$admins = $count("SELECT COUNT(*) FROM users WHERE role = 'facilities_staff'");
if ($admins < 1) {
    fwrite(STDERR, "Aborted: no Facilities Staff account exists, so you would be locked out.\n"
        . "Create one first: php database/create_admin.php \"Name\" email password\n");
    exit(1);
}

$stats = [
    'tickets'            => $count('SELECT COUNT(*) FROM tickets'),
    'attachment records' => $count('SELECT COUNT(*) FROM ticket_attachments'),
    'non-staff users'    => $count("SELECT COUNT(*) FROM users WHERE role <> 'facilities_staff'"),
];
echo "Database: " . $pdo->query('SELECT DATABASE()')->fetchColumn() . PHP_EOL;
echo "Facilities Staff accounts that will be KEPT: {$admins}" . PHP_EOL;
foreach ($pdo->query("SELECT email FROM users WHERE role = 'facilities_staff'") as $row) {
    echo "  - {$row['email']}" . PHP_EOL;
}
echo "Will be DELETED:" . PHP_EOL;
foreach ($stats as $label => $n) {
    echo "  - {$n} {$label}" . PHP_EOL;
}

if (!$confirm) {
    echo PHP_EOL . "Dry run only. Add --yes to actually delete." . PHP_EOL;
    exit(0);
}

try {
    $keepAvatars = $pdo->query("SELECT avatar_path FROM users WHERE role = 'facilities_staff' AND avatar_path IS NOT NULL")
        ->fetchAll(PDO::FETCH_COLUMN);

    $hasHistory = (bool) $pdo->query("SHOW TABLES LIKE 'ticket_history'")->fetchColumn();
    if ($hasHistory) {
        $pdo->exec('DELETE FROM ticket_history');
    }
    $pdo->exec('DELETE FROM ticket_attachments');
    $pdo->exec('DELETE FROM tickets');
    $pdo->exec('DELETE FROM auth_attempts');
    $pdo->exec("DELETE FROM users WHERE role <> 'facilities_staff'");

    foreach (array_merge(['ticket_attachments', 'tickets', 'auth_attempts', 'users'], $hasHistory ? ['ticket_history'] : []) as $t) {
        $pdo->exec("ALTER TABLE `{$t}` AUTO_INCREMENT = 1");
    }

    // Remove uploaded files that no longer belong to anything.
    $removed = 0;
    $public = realpath(__DIR__ . '/../public');
    foreach (['uploads/tickets', 'uploads/avatars'] as $dir) {
        foreach (glob($public . '/' . $dir . '/*') ?: [] as $file) {
            if (!is_file($file) || basename($file) === '.gitkeep') {
                continue;
            }
            if (in_array($dir . '/' . basename($file), $keepAvatars, true)) {
                continue;
            }
            if (@unlink($file)) {
                $removed++;
            }
        }
    }

    echo PHP_EOL . "Done. Data wiped, {$removed} uploaded file(s) removed, Facilities Staff accounts kept." . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Reset failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}