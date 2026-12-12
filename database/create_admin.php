<?php
declare(strict_types=1);

/**
 * Create (or promote) a Facilities Staff account (the administrator role) from the command line.
 * Also the way to reset a forgotten Facilities Staff password.
 *
 *   php database/create_admin.php "Full Name" staff@campus.ac.id "StrongPassword!"
 *   php database/create_admin.php --role=field_technician "Nama Teknisi" tech@campus.ac.id "Password123!"
 *
 * If the email already exists, that account is updated (role + password).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../config/db.php';

$args = array_slice($argv, 1);
$role = 'facilities_staff';
foreach ($args as $i => $a) {
    if (str_starts_with($a, '--role=')) {
        $role = substr($a, 7);
        unset($args[$i]);
    }
}
$args = array_values($args);

$allowed = ['reporter', 'facilities_staff', 'field_technician'];
if (count($args) !== 3 || !in_array($role, $allowed, true)) {
    fwrite(STDERR, "Usage: php database/create_admin.php [--role=facilities_staff] \"Full Name\" email password\n");
    exit(1);
}
[$name, $email, $password] = $args;
$email = strtolower(trim($email));

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
    fwrite(STDERR, "Invalid email, or password shorter than 8 characters.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$exists = $pdo->prepare('SELECT id FROM users WHERE email = :e');
$exists->execute(['e' => $email]);
$id = $exists->fetchColumn();

if ($id) {
    $pdo->prepare('UPDATE users SET full_name = :n, role = :r, password_hash = :p WHERE id = :id')
        ->execute(['n' => $name, 'r' => $role, 'p' => $hash, 'id' => $id]);
    echo "Updated existing account {$email} -> role {$role}\n";
} else {
    $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role) VALUES (:n, :e, :p, :r)')
        ->execute(['n' => $name, 'e' => $email, 'p' => $hash, 'r' => $role]);
    echo "Created {$role} account {$email}\n";
}