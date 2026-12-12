<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

/*
 * Application flags (all configurable through .env / real environment variables)
 *
 *  APP_ENV                 production | local   (default: production -> safest)
 *
 * Everyone who self-registers becomes a Reporter (no role choice) in every environment.
 * Facilities Staff and Field Technician accounts are created by Facilities Staff (Manage users).
 */
define('APP_ENV', strtolower(env('APP_ENV', 'production') ?? 'production'));
define('APP_IS_PRODUCTION', APP_ENV === 'production');

if (APP_IS_PRODUCTION) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

// New names (match .env.example) with fallback to the legacy names used before.
$dbHost = env('DB_HOST', env('DB_HOST', '127.0.0.1'));
$dbPort = env('DB_PORT', '3306');
$dbName = env('DB_DATABASE', env('DB_NAME', 'campusops_db'));
$dbUser = env('DB_USERNAME', env('DB_USER', 'root'));
$dbPass = env('DB_PASSWORD', env('DB_PASS', ''));
$dbCharset = 'utf8mb4';

$dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset={$dbCharset}";

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

try {
    $pdo = new PDO($dsn, (string) $dbUser, (string) $dbPass, $options);
} catch (PDOException $e) {
    error_log('[CampusOps] Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    $detail = APP_IS_PRODUCTION ? '' : ' (' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . ')';
    echo 'Koneksi database gagal. Silakan hubungi administrator.' . $detail;
    exit(1);
}