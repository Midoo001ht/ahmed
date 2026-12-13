<?php
declare(strict_types=1);

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'lib.php') {
    http_response_code(404);
    exit;
}

function kochat_config(): array
{
    static $config = null;
    if ($config === null) {
        $path = __DIR__ . '/config.php';
        if (!is_file($path)) {
            throw new RuntimeException('config.php is missing. Copy config.sample.php to config.php.');
        }
        $config = require $path;
    }
    return $config;
}

function kochat_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $c = kochat_config();
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    if (($c['db_driver'] ?? 'mysql') === 'sqlite') {
        $pdo = new PDO('sqlite:' . $c['sqlite_path'], null, null, $options);
        $text = 'TEXT';
        $auto = 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $suffix = '';
    } else {
        $pdo = new PDO(
            "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4",
            $c['db_user'],
            $c['db_pass'],
            $options
        );
        $text = 'LONGTEXT';
        $auto = 'INT AUTO_INCREMENT PRIMARY KEY';
        $suffix = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id $auto,
        name VARCHAR(120) NOT NULL,
        email VARCHAR(190) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(20) NOT NULL DEFAULT 'Client',
        created_at VARCHAR(32) NOT NULL
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS products (
        id VARCHAR(32) PRIMARY KEY,
        sort_order INT NOT NULL DEFAULT 0,
        data $text NOT NULL
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workers (
        id VARCHAR(32) PRIMARY KEY,
        data $text NOT NULL
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS credits_log (
        id $auto,
        worker_id VARCHAR(32) NOT NULL,
        worker_name VARCHAR(120) NOT NULL,
        new_credits DECIMAL(12,2) NOT NULL,
        created_at VARCHAR(32) NOT NULL
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS orders (
        id $auto,
        order_ref VARCHAR(32) NOT NULL,
        data $text NOT NULL,
        total DECIMAL(12,2) NOT NULL,
        created_at VARCHAR(32) NOT NULL
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        k VARCHAR(64) PRIMARY KEY,
        v VARCHAR(255) NOT NULL
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (
        id $auto,
        bucket VARCHAR(190) NOT NULL,
        created_at INT NOT NULL
    )$suffix");
    return $pdo;
}

function kochat_now(): string
{
    return gmdate('Y-m-d H:i:s');
}

function kochat_client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
}

/** True while $bucket has been hit fewer than $max times within $windowSeconds. */
function kochat_rate_ok(string $bucket, int $max, int $windowSeconds): bool
{
    $db = kochat_db();
    $db->prepare('DELETE FROM rate_limits WHERE created_at < ?')->execute([time() - 86400]);
    $stmt = $db->prepare('SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND created_at >= ?');
    $stmt->execute([$bucket, time() - $windowSeconds]);
    return (int)$stmt->fetchColumn() < $max;
}

function kochat_rate_hit(string $bucket): void
{
    kochat_db()->prepare('INSERT INTO rate_limits (bucket, created_at) VALUES (?, ?)')->execute([$bucket, time()]);
}

/** Counts this call and returns false when $bucket was already hit $max times within $windowSeconds. */
function kochat_rate_limit(string $bucket, int $max, int $windowSeconds): bool
{
    if (!kochat_rate_ok($bucket, $max, $windowSeconds)) {
        return false;
    }
    kochat_rate_hit($bucket);
    return true;
}

function kochat_setting(string $key): ?string
{
    $stmt = kochat_db()->prepare('SELECT v FROM settings WHERE k = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string)$value;
}

function kochat_set_setting(string $key, string $value): void
{
    $db = kochat_db();
    $db->prepare('DELETE FROM settings WHERE k = ?')->execute([$key]);
    $db->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$key, $value]);
}

function kochat_start_session(): void
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('kochat_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}
