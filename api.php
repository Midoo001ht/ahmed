<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const GENDERS = ['MEN', 'WOMEN'];
const MATERIALS = ['Pending Confirmation', 'GOLD PLATED', 'PURE SILVER'];
const SECTIONS = ['GOLD PLATED', 'PURE SILVER'];
const MOTIFS = ['set-ornamental', 'pendant', 'parure', 'ring'];
const PAYMENTS = ['Cash on Delivery', 'Bank Transfer', 'Atelier Pickup'];
const MAX_IMAGE_BYTES = 3 * 1024 * 1024;

function reply(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $error, int $status = 400): void
{
    reply(['ok' => false, 'error' => $error], $status);
}

function str_field($value, int $max, bool $required = false): string
{
    $value = is_scalar($value) ? trim((string)$value) : '';
    if ($required && $value === '') {
        fail('Invalid request.');
    }
    return mb_substr($value, 0, $max);
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_owner(): void
{
    if ((current_user()['role'] ?? '') !== 'Site Owner') {
        fail('Admin access required.', 403);
    }
}

function clean_product($p): array
{
    if (!is_array($p)) {
        fail('Invalid request.');
    }
    $id = str_field($p['id'] ?? '', 32, true);
    if (!preg_match('/^MK-\d{3,6}$/', $id)) {
        fail('Invalid request.');
    }
    $gender = in_array($p['gender'] ?? '', GENDERS, true) ? $p['gender'] : 'WOMEN';
    $material = in_array($p['material'] ?? '', MATERIALS, true) ? $p['material'] : 'Pending Confirmation';
    $section = in_array($p['provisionalMaterialSection'] ?? '', SECTIONS, true) ? $p['provisionalMaterialSection'] : 'GOLD PLATED';
    $sizes = [];
    foreach (is_array($p['sizes'] ?? null) ? $p['sizes'] : [] as $size) {
        $size = str_field($size, 30);
        if ($size !== '') {
            $sizes[] = $size;
        }
    }
    $image = $p['imageDataUrl'] ?? null;
    if ($image !== null) {
        if (!is_string($image)
            || strlen($image) > MAX_IMAGE_BYTES
            || !preg_match('#^data:image/(jpeg|png|webp|gif);base64,[A-Za-z0-9+/=]+$#', $image)) {
            fail('Invalid image.');
        }
    }
    return [
        'id' => $id,
        'name' => str_field($p['name'] ?? '', 120, true),
        'photoNote' => str_field($p['photoNote'] ?? '', 200),
        'gender' => $gender,
        'material' => $material,
        'provisionalMaterialSection' => $section,
        'price' => max(0, min(1000000, round((float)($p['price'] ?? 0), 2))),
        'currency' => 'TND',
        'stock' => str_field($p['stock'] ?? 'In Stock', 40) ?: 'In Stock',
        'sizes' => array_slice($sizes, 0, 20) ?: ['Standard'],
        'description' => str_field($p['description'] ?? '', 1000),
        'imageDataUrl' => $image,
        'motif' => in_array($p['motif'] ?? '', MOTIFS, true) ? $p['motif'] : 'ring',
    ];
}

function clean_worker($w): array
{
    if (!is_array($w)) {
        fail('Invalid request.');
    }
    $id = str_field($w['id'] ?? '', 32, true);
    if (!preg_match('/^CHK-WRK-\d{3,6}$/', $id)) {
        fail('Invalid request.');
    }
    return [
        'id' => $id,
        'name' => str_field($w['name'] ?? '', 120, true),
        'role' => str_field($w['role'] ?? 'Worker', 60) ?: 'Worker',
        'phone' => str_field($w['phone'] ?? '', 40),
        'credits' => max(0, min(100000000, round((float)($w['credits'] ?? 0), 2))),
    ];
}

function save_product(PDO $db, array $product, ?int $sort = null): void
{
    $json = json_encode($product, JSON_UNESCAPED_UNICODE);
    $exists = $db->prepare('SELECT sort_order FROM products WHERE id = ?');
    $exists->execute([$product['id']]);
    $row = $exists->fetch();
    if ($row) {
        $db->prepare('UPDATE products SET data = ?, sort_order = ? WHERE id = ?')
            ->execute([$json, $sort ?? (int)$row['sort_order'], $product['id']]);
    } else {
        if ($sort === null) {
            $sort = (int)$db->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM products')->fetchColumn();
        }
        $db->prepare('INSERT INTO products (id, sort_order, data) VALUES (?, ?, ?)')
            ->execute([$product['id'], $sort, $json]);
    }
}

function log_credits(PDO $db, array $worker): void
{
    $db->prepare('INSERT INTO credits_log (worker_id, worker_name, new_credits, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$worker['id'], $worker['name'], $worker['credits'], kochat_now()]);
}

function load_products(PDO $db): array
{
    $rows = $db->query('SELECT data FROM products ORDER BY sort_order, id')->fetchAll();
    return array_map(fn($r) => json_decode($r['data'], true), $rows);
}

try {
    kochat_start_session();
    $db = kochat_db();
    $action = (string)($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    $in = [];
    if ($action !== 'bootstrap') {
        // JSON-only POSTs: plain HTML forms on other sites cannot send these (CSRF protection with SameSite cookies).
        if ($method !== 'POST' || stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
            fail('Invalid request.', 405);
        }
        $raw = file_get_contents('php://input', false, null, 0, MAX_IMAGE_BYTES + 65536);
        $in = json_decode($raw ?: '{}', true);
        if (!is_array($in)) {
            fail('Invalid request.');
        }
    }

    switch ($action) {
        case 'bootstrap':
            $data = [
                'ok' => true,
                'user' => current_user(),
                'products' => load_products($db),
                'catalogSeeded' => kochat_setting('catalog_seeded') === '1',
            ];
            if ((current_user()['role'] ?? '') === 'Site Owner') {
                $data['workers'] = array_map(
                    fn($r) => json_decode($r['data'], true),
                    $db->query('SELECT data FROM workers ORDER BY id')->fetchAll()
                );
                $data['creditsLog'] = array_map(fn($r) => [
                    'workerId' => $r['worker_id'],
                    'workerName' => $r['worker_name'],
                    'newCredits' => (float)$r['new_credits'],
                    'timestamp' => $r['created_at'] . ' UTC',
                ], $db->query('SELECT * FROM credits_log ORDER BY id DESC LIMIT 50')->fetchAll());
                $data['ordersCount'] = (int)$db->query('SELECT COUNT(*) FROM orders')->fetchColumn();
            }
            reply($data);

        case 'login':
            $email = strtolower(str_field($in['email'] ?? '', 190));
            $password = (string)($in['password'] ?? '');
            // Only failed attempts count, per IP, so strangers cannot lock the owner out of their own account.
            $bucket = 'login-fail:' . kochat_client_ip();
            if (!kochat_rate_ok($bucket, 10, 900)) {
                fail('Too many attempts. Please wait a few minutes.', 429);
            }
            $stmt = $db->prepare('SELECT * FROM users WHERE email = ?');
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            if (!$user || !password_verify($password, $user['password_hash'])) {
                kochat_rate_hit($bucket);
                usleep(300000);
                fail('Invalid email or password. Please check your credentials.', 401);
            }
            session_regenerate_id(true);
            $_SESSION['user'] = ['name' => $user['name'], 'email' => $user['email'], 'role' => $user['role']];
            reply(['ok' => true, 'user' => $_SESSION['user']]);

        case 'signup':
            $name = str_field($in['name'] ?? '', 120);
            $email = strtolower(str_field($in['email'] ?? '', 190));
            $password = (string)($in['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8 || strlen($password) > 200) {
                fail('Please check your name, email and password (8+ characters).');
            }
            if (!kochat_rate_limit('signup:' . kochat_client_ip(), 5, 3600)) {
                fail('Too many attempts. Please wait a few minutes.', 429);
            }
            $check = $db->prepare('SELECT 1 FROM users WHERE email = ?');
            $check->execute([$email]);
            if ($check->fetchColumn()) {
                fail('An account with this email already exists.', 409);
            }
            $db->prepare("INSERT INTO users (name, email, password_hash, role, created_at) VALUES (?, ?, ?, 'Client', ?)")
                ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), kochat_now()]);
            session_regenerate_id(true);
            $_SESSION['user'] = ['name' => $name, 'email' => $email, 'role' => 'Client'];
            reply(['ok' => true, 'user' => $_SESSION['user']]);

        case 'logout':
            $_SESSION = [];
            session_destroy();
            reply(['ok' => true]);

        case 'place_order':
            if (!kochat_rate_limit('order:' . kochat_client_ip(), 20, 3600)) {
                fail('Too many attempts. Please wait a few minutes.', 429);
            }
            $items = [];
            $total = 0.0;
            $prices = [];
            foreach (load_products($db) as $p) {
                $prices[$p['id']] = (float)$p['price'];
            }
            foreach (array_slice(is_array($in['items'] ?? null) ? $in['items'] : [], 0, 50) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = str_field($item['id'] ?? '', 32);
                $qty = max(1, min(99, (int)($item['qty'] ?? 1)));
                if (!preg_match('/^MK-\d{3,6}$/', $id) || ($prices && !isset($prices[$id]))) {
                    continue;
                }
                $items[] = ['id' => $id, 'qty' => $qty, 'size' => str_field($item['size'] ?? '', 30)];
                $total += ($prices[$id] ?? 0) * $qty;
            }
            if (!$items) {
                fail('Invalid request.');
            }
            $order = [
                'name' => str_field($in['name'] ?? '', 120, true),
                'phone' => str_field($in['phone'] ?? '', 40, true),
                'email' => str_field($in['email'] ?? '', 190),
                'address' => str_field($in['address'] ?? '', 500, true),
                'payment' => in_array($in['payment'] ?? '', PAYMENTS, true) ? $in['payment'] : 'Cash on Delivery',
                'items' => $items,
            ];
            $ref = str_field($in['order_ref'] ?? '', 32);
            if (!preg_match('/^CHK-ORD-\d{6}$/', $ref)) {
                $ref = 'CHK-ORD-' . random_int(100000, 999999);
            }
            $db->prepare('INSERT INTO orders (order_ref, data, total, created_at) VALUES (?, ?, ?, ?)')
                ->execute([$ref, json_encode($order, JSON_UNESCAPED_UNICODE), $total, kochat_now()]);
            reply(['ok' => true, 'order_ref' => $ref]);

        case 'save_product':
            require_owner();
            save_product($db, clean_product($in['product'] ?? null));
            kochat_set_setting('catalog_seeded', '1');
            reply(['ok' => true]);

        case 'replace_products':
            require_owner();
            $list = is_array($in['products'] ?? null) ? array_slice($in['products'], 0, 500) : [];
            $clean = array_map('clean_product', $list);
            $db->beginTransaction();
            $db->exec('DELETE FROM products');
            foreach ($clean as $i => $product) {
                save_product($db, $product, $i + 1);
            }
            kochat_set_setting('catalog_seeded', '1');
            $db->commit();
            reply(['ok' => true]);

        case 'delete_product':
            require_owner();
            $db->prepare('DELETE FROM products WHERE id = ?')->execute([str_field($in['id'] ?? '', 32, true)]);
            reply(['ok' => true]);

        case 'add_worker':
        case 'save_credits':
            require_owner();
            $worker = clean_worker($in['worker'] ?? null);
            $db->prepare('DELETE FROM workers WHERE id = ?')->execute([$worker['id']]);
            $db->prepare('INSERT INTO workers (id, data) VALUES (?, ?)')
                ->execute([$worker['id'], json_encode($worker, JSON_UNESCAPED_UNICODE)]);
            log_credits($db, $worker);
            reply(['ok' => true]);

        case 'delete_worker':
            require_owner();
            $db->prepare('DELETE FROM workers WHERE id = ?')->execute([str_field($in['id'] ?? '', 32, true)]);
            reply(['ok' => true]);

        default:
            fail('Invalid request.', 404);
    }
} catch (Throwable $e) {
    error_log('KOCHAT api.php: ' . $e->getMessage());
    fail('Server error. Please try again later.', 500);
}
