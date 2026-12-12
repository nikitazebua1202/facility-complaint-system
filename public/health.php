<?php
declare(strict_types=1);

/*
 * Health-check endpoint (Project Charter RSK-04 / KPI-05) for uptime monitoring and the CI smoke test.
 *
 *   GET /health.php  ->  200 {"status":"ok","database":"ok",...}
 *                        503 {"status":"error","database":"unreachable",...}
 *
 * Public, no login, and reveals no configuration details (host, user, error text).
 * It does not load config/db.php on purpose: that file stops with an HTML error page when the
 * database is down, while monitoring tools need a JSON answer with HTTP 503.
 */

require_once __DIR__ . '/../config/env.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$started = microtime(true);
$database = 'ok';

try {
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST', '127.0.0.1'),
        env('DB_PORT', '3306'),
        env('DB_DATABASE', env('DB_NAME', 'campusops_db'))
    );
    $pdo = new PDO($dsn, (string) env('DB_USERNAME', env('DB_USER', 'root')), (string) env('DB_PASSWORD', env('DB_PASS', '')), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 3,
    ]);
    // The tickets table must be reachable, not only the server.
    $pdo->query('SELECT 1 FROM tickets LIMIT 1');
} catch (Throwable $e) {
    error_log('[CampusOps] health check failed: ' . $e->getMessage());
    $database = 'unreachable';
}

$ok = ($database === 'ok');
http_response_code($ok ? 200 : 503);

echo json_encode([
    'status'           => $ok ? 'ok' : 'error',
    'app'              => 'CampusOps',
    'database'         => $database,
    'response_time_ms' => (int) round((microtime(true) - $started) * 1000),
    'checked_at'       => gmdate('Y-m-d\TH:i:s\Z'),
], JSON_UNESCAPED_SLASHES);