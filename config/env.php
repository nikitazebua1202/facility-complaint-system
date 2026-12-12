<?php
declare(strict_types=1);

/**
 * Minimal .env loader (no Composer needed).
 * Real environment variables (Apache SetEnv, Docker, hosting panel) always win over .env.
 */
function env_load(string $file): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    if (!is_file($file) || !is_readable($file)) {
        return $cache;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
            $value = substr($value, 1, -1);
        } else {
            $value = trim(preg_replace('/\s+#.*$/', '', $value) ?? $value);
        }
        $cache[$key] = $value;
    }
    return $cache;
}

function env(string $key, ?string $default = null): ?string
{
    $real = getenv($key);
    if ($real !== false && $real !== '') {
        return $real;
    }
    $file = env_load(__DIR__ . '/../.env');
    return array_key_exists($key, $file) && $file[$key] !== '' ? $file[$key] : $default;
}

function env_bool(string $key, bool $default = false): bool
{
    $v = env($key);
    if ($v === null) {
        return $default;
    }
    return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}
