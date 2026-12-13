<?php
declare(strict_types=1);

// One-time owner account setup. Delete this file from the server once the owner exists.
require __DIR__ . '/lib.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

$message = '';
try {
    $db = kochat_db();
    $ownerExists = (bool)$db->query("SELECT 1 FROM users WHERE role = 'Site Owner' LIMIT 1")->fetchColumn();
    if (!$ownerExists && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $config = kochat_config();
        $key = (string)($_POST['setup_key'] ?? '');
        $name = trim((string)($_POST['name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $configuredKey = (string)($config['setup_key'] ?? '');
        if (!kochat_rate_limit('setup:' . kochat_client_ip(), 5, 3600)) {
            $message = 'Too many attempts. Try again later.';
        } elseif ($configuredKey === '' || str_starts_with($configuredKey, 'CHANGE_ME') || !hash_equals($configuredKey, $key)) {
            $message = 'Wrong setup key (set a real setup_key in config.php).';
        } elseif ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
            $message = 'Enter a name, a valid email and a password of at least 12 characters.';
        } else {
            $db->prepare('DELETE FROM users WHERE email = ?')->execute([$email]);
            $db->prepare("INSERT INTO users (name, email, password_hash, role, created_at) VALUES (?, ?, ?, 'Site Owner', ?)")
                ->execute([mb_substr($name, 0, 120), $email, password_hash($password, PASSWORD_DEFAULT), kochat_now()]);
            $ownerExists = true;
            $message = 'Owner account created. Delete setup.php from the server now.';
        }
    }
} catch (Throwable $e) {
    error_log('KOCHAT setup.php: ' . $e->getMessage());
    $ownerExists = false;
    $message = 'Database error: check config.php.';
}
$h = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="UTF-8"><meta name="robots" content="noindex"><title>KOCHAT setup</title>
<style>body{font-family:system-ui;background:#0e0c0a;color:#f3efe7;max-width:420px;margin:60px auto;padding:0 16px}input,button{width:100%;padding:10px;margin:6px 0;box-sizing:border-box}button{background:#d6bd91;border:0;cursor:pointer}p{color:#d6bd91}</style>
</head>
<body>
<h1>KOCHAT owner setup</h1>
<?php if ($message !== ''): ?><p><?= $h($message) ?></p><?php endif; ?>
<?php if ($ownerExists): ?>
  <p>An owner account exists. Setup is locked. Delete setup.php from the server.</p>
<?php else: ?>
  <form method="post" autocomplete="off">
    <input name="setup_key" type="password" placeholder="Setup key (from config.php)" required>
    <input name="name" placeholder="Owner name" value="KOCHAT Owner" required>
    <input name="email" type="email" placeholder="Owner email" required>
    <input name="password" type="password" placeholder="New password (12+ characters)" minlength="12" required>
    <button type="submit">Create owner account</button>
  </form>
<?php endif; ?>
</body>
</html>
