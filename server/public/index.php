<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/');
if ($path === '') {
    $path = '/';
}

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Serve the web app for non-API routes (Apache serves real static files directly).
if ($path === '/' || !str_starts_with($path, '/api/')) {
    $index = __DIR__ . '/index.html';
    if (is_file($index)) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
        readfile($index);
        exit;
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found\n";
    exit;
}

try {
    kvl_route($method, $path);
} catch (Throwable $e) {
    error_log('[kvl] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $debug = getenv('APP_DEBUG') === '1';
    kvl_json(['error' => $debug ? $e->getMessage() : 'Server error'], 500);
}

function kvl_route(string $method, string $path): void
{
    if ($path === '/api/health' && $method === 'GET') {
        $pdo = kvl_db();
        $pdo->query('SELECT 1');
        kvl_json([
            'ok'      => true,
            'driver'  => kvl_driver(),
            'schema'  => KVL_SCHEMA_VERSION,
            'time'    => date('c'),
        ]);
    }

    if ($path === '/api/auth/login' && $method === 'POST') {
        kvl_login();
    }
    if ($path === '/api/auth/register' && $method === 'POST') {
        kvl_register();
    }
    if ($path === '/api/auth/logout' && $method === 'POST') {
        $token = kvl_bearer();
        if ($token) {
            kvl_db()->prepare('DELETE FROM kvl_tokens WHERE token_hash = ?')->execute([hash('sha256', $token)]);
        }
        kvl_json(['ok' => true]);
    }
    if ($path === '/api/auth/me' && $method === 'GET') {
        $user = kvl_require_auth();
        kvl_json(['ok' => true, 'user' => kvl_public_user($user)]);
    }
    if ($path === '/api/auth/password' && $method === 'POST') {
        kvl_change_password();
    }

    if ($path === '/api/bootstrap' && $method === 'GET') {
        $user = kvl_require_auth();
        kvl_json(['ok' => true, 'user' => kvl_public_user($user), 'state' => kvl_state($user)]);
    }
    if ($path === '/api/bootstrap' && $method === 'PUT') {
        $user = kvl_require_auth();
        $body = kvl_body();
        $state = $body['state'] ?? $body;
        if (!is_array($state) || !isset($state['keys']) || !is_array($state['keys'])) {
            kvl_fail('Invalid state payload', 422);
        }
        kvl_save_state($user, $state);
        kvl_json(['ok' => true, 'savedAt' => date('c')]);
    }

    if ($path === '/api/users' && $method === 'POST') {
        kvl_create_user();
    }
    if (preg_match('#^/api/users/(\d+)$#', $path, $m) && $method === 'PATCH') {
        kvl_update_user((int) $m[1]);
    }
    if (preg_match('#^/api/users/(\d+)/credits$#', $path, $m) && $method === 'POST') {
        kvl_add_credits((int) $m[1]);
    }

    if ($path === '/api/loader/check' && $method === 'GET') {
        kvl_loader_check();
    }

    if ($path === '/api/bots/connect' && $method === 'POST') {
        kvl_bot_connect();
    }
    if ($path === '/api/bot/webhook' && ($method === 'POST' || $method === 'GET')) {
        kvl_bot_webhook();
    }

    kvl_fail('Not found', 404);
}

/* ------------------------------ auth routes ------------------------------ */

function kvl_login(): void
{
    $body = kvl_body();
    $username = strtolower(kvl_str($body['username'] ?? '', 25));
    $password = (string) ($body['password'] ?? '');

    if ($username === '' || $password === '') {
        kvl_fail('Username and password are required', 422);
    }
    $ip = kvl_client_ip();
    if (kvl_login_blocked($username, $ip)) {
        kvl_fail('Too many attempts. Try again in 10 minutes.', 429);
    }

    $st = kvl_db()->prepare('SELECT * FROM kvl_users WHERE username = ? LIMIT 1');
    $st->execute([$username]);
    $user = $st->fetch();

    if (!$user || !password_verify($password, (string) $user['password_hash'])) {
        kvl_login_failed($username, $ip);
        kvl_fail('Incorrect username or password', 401);
    }
    if ((int) $user['status'] !== 1) {
        kvl_fail('This account is banned. Contact the owner.', 403);
    }

    kvl_login_ok($username, $ip);
    $token = kvl_issue_token((int) $user['id']);
    kvl_json(['ok' => true, 'token' => $token, 'user' => kvl_public_user($user)]);
}

function kvl_register(): void
{
    $body = kvl_body();
    $username = strtolower(kvl_str($body['username'] ?? '', 25));
    $fullname = kvl_str($body['fullname'] ?? '', 40);
    $email = kvl_str($body['email'] ?? '', 80);
    $password = (string) ($body['password'] ?? '');
    $referral = strtoupper(kvl_str($body['referral'] ?? '', 30));

    if (!preg_match('/^[a-z0-9_]{4,25}$/i', $username)) {
        kvl_fail('Username must be 4-25 characters (letters, numbers or underscore)', 422);
    }
    if (strlen($password) < 6 || strlen($password) > 100) {
        kvl_fail('Password must be at least 6 characters', 422);
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        kvl_fail('Invalid email address', 422);
    }
    if ($referral === '') {
        kvl_fail('Referral code is required', 422);
    }

    $pdo = kvl_db();
    $st = $pdo->prepare('SELECT * FROM kvl_users WHERE username = ? LIMIT 1');
    $st->execute([$username]);
    if ($st->fetch()) {
        kvl_fail('This username is already taken', 409);
    }

    $st = $pdo->prepare('SELECT * FROM kvl_refs WHERE code = ? LIMIT 1');
    $st->execute([$referral]);
    $ref = $st->fetch();
    if (!$ref) {
        kvl_fail('Invalid referral code', 422);
    }
    $maxUses = (int) $ref['max_uses'];
    if ($maxUses > 0 && (int) $ref['used'] >= $maxUses) {
        kvl_fail('This referral code has already been used', 422);
    }

    $role = kvl_role((string) $ref['role']);
    $saldo = (int) $ref['saldo'];

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'INSERT INTO kvl_users (username, fullname, email, password_hash, role, status, saldo, created_at, created_by)
             VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)'
        );
        $st->execute([
            $username,
            $fullname !== '' ? $fullname : $username,
            $email,
            password_hash($password, PASSWORD_DEFAULT),
            $role,
            $saldo,
            kvl_now(),
            $ref['created_by'] ?? null,
        ]);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE kvl_refs SET used = used + 1 WHERE id = ?')->execute([(int) $ref['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $st = $pdo->prepare('SELECT * FROM kvl_users WHERE id = ?');
    $st->execute([$userId]);
    $user = $st->fetch();

    $token = kvl_issue_token($userId);
    kvl_json(['ok' => true, 'token' => $token, 'user' => kvl_public_user($user)], 201);
}

function kvl_change_password(): void
{
    $user = kvl_require_auth();
    $body = kvl_body();
    $current = (string) ($body['current'] ?? '');
    $new = (string) ($body['new'] ?? '');

    if (!password_verify($current, (string) $user['password_hash'])) {
        kvl_fail('Current password is incorrect', 401);
    }
    if (strlen($new) < 6 || strlen($new) > 100) {
        kvl_fail('New password must be at least 6 characters', 422);
    }

    $pdo = kvl_db();
    $pdo->prepare('UPDATE kvl_users SET password_hash = ?, updated_at = ? WHERE id = ?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), kvl_now(), (int) $user['id']]);
    $pdo->prepare('DELETE FROM kvl_tokens WHERE user_id = ?')->execute([(int) $user['id']]);
    $token = kvl_issue_token((int) $user['id']);
    kvl_json(['ok' => true, 'token' => $token]);
}

/* ------------------------------ user routes ------------------------------ */

function kvl_create_user(): void
{
    $me = kvl_require_auth(); // owner or admin
    if (!in_array($me['role'], ['owner','admin'], true)) kvl_fail('Access denied', 403);
    $body = kvl_body();
    $username = strtolower(kvl_str($body['username'] ?? '', 25));
    $fullname = kvl_str($body['fullname'] ?? '', 40);
    $password = (string) ($body['password'] ?? '');
    $role = kvl_role((string) ($body['role'] ?? 'reseller'));
    if ($me['role'] !== 'owner') $role = 'reseller';
    $saldo = kvl_int($body['saldo'] ?? 0, 0, 0, PHP_INT_MAX);

    if (!preg_match('/^[a-z0-9_]{4,25}$/i', $username)) {
        kvl_fail('Username must be 4-25 characters (letters, numbers or underscore)', 422);
    }
    if (strlen($password) < 6 || strlen($password) > 100) {
        kvl_fail('Password must be at least 6 characters', 422);
    }

    $pdo = kvl_db();
    $st = $pdo->prepare('SELECT id FROM kvl_users WHERE username = ? LIMIT 1');
    $st->execute([$username]);
    if ($st->fetch()) {
        kvl_fail('This username is already taken', 409);
    }

    $st = $pdo->prepare(
        'INSERT INTO kvl_users (username, fullname, email, password_hash, role, status, saldo, created_at, created_by)
         VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)'
    );
    $st->execute([
        $username,
        $fullname !== '' ? $fullname : $username,
        '',
        password_hash($password, PASSWORD_DEFAULT),
        $role,
        $saldo,
        kvl_now(),
        (int)$me['id'],
    ]);
    $id = (int) $pdo->lastInsertId();

    $st = $pdo->prepare('SELECT * FROM kvl_users WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();

    kvl_json(['ok' => true, 'user' => kvl_shape_user($row)], 201);
}

function kvl_update_user(int $id): void
{
    $me = kvl_require_auth('owner');
    $body = kvl_body();
    $pdo = kvl_db();

    $st = $pdo->prepare('SELECT * FROM kvl_users WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $target = $st->fetch();
    if (!$target) {
        kvl_fail('User not found', 404);
    }

    $role = array_key_exists('role', $body) ? kvl_role((string) $body['role']) : (string) $target['role'];
    $status = array_key_exists('status', $body) ? (((int) $body['status']) === 1 ? 1 : 0) : (int) $target['status'];
    $saldo = array_key_exists('saldo', $body) ? kvl_int($body['saldo'], 0, 0, PHP_INT_MAX) : (int) $target['saldo'];

    if ((int) $target['id'] === (int) $me['id']) {
        if ($role !== 'owner' || $status !== 1) {
            kvl_fail('You cannot demote or ban your own owner account', 422);
        }
    }

    if ((string) $target['role'] === 'owner' && ($role !== 'owner' || $status !== 1)) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM kvl_users WHERE role = ? AND status = 1 AND id <> ?');
        $st->execute(['owner', (int) $target['id']]);
        if ((int) $st->fetchColumn() === 0) {
            kvl_fail('At least one active owner is required', 422);
        }
    }

    $pdo->prepare('UPDATE kvl_users SET role = ?, status = ?, saldo = ?, updated_at = ? WHERE id = ?')
        ->execute([$role, $status, $saldo, kvl_now(), $id]);

    $st = $pdo->prepare('SELECT * FROM kvl_users WHERE id = ?');
    $st->execute([$id]);
    kvl_json(['ok' => true, 'user' => kvl_shape_user($st->fetch())]);
}

function kvl_add_credits(int $id): void
{
    kvl_require_auth('owner');
    $body = kvl_body();
    $amount = kvl_int($body['amount'] ?? 0, 0, 1, 1000000000);
    if ($amount < 1) {
        kvl_fail('Enter a valid amount', 422);
    }

    $pdo = kvl_db();
    $st = $pdo->prepare('SELECT * FROM kvl_users WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $target = $st->fetch();
    if (!$target) {
        kvl_fail('User not found', 404);
    }
    if ((string) $target['role'] === 'owner') {
        kvl_fail('Owner wallet is unlimited', 422);
    }

    $pdo->prepare('UPDATE kvl_users SET saldo = saldo + ?, updated_at = ? WHERE id = ?')
        ->execute([$amount, kvl_now(), $id]);

    $st = $pdo->prepare('SELECT * FROM kvl_users WHERE id = ?');
    $st->execute([$id]);
    kvl_json(['ok' => true, 'user' => kvl_shape_user($st->fetch())]);
}

/* ------------------------------ bot runtime ------------------------------ */

function kvl_http_json(string $url, array $payload): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) return ['ok' => false, 'error' => $err ?: 'curl error', 'status' => $code];
    $data = json_decode($raw, true);
    return ['ok' => $code >= 200 && $code < 300 && is_array($data) && !empty($data['ok']), 'status' => $code, 'data' => $data, 'raw' => $raw];
}

function kvl_bot_webhook_url(string $botId): string
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $scheme = (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) ? (string)$_SERVER['HTTP_X_FORWARDED_PROTO'] : 'https';
    return $scheme . '://' . $host . '/api/bot/webhook?bot_id=' . rawurlencode($botId);
}

function kvl_bot_connect(): void
{
    $user = kvl_require_auth();
    if (($user['role'] ?? '') !== 'owner' || strtolower((string)$user['username']) !== 'kamlesh') {
        kvl_fail('Access denied', 403);
    }
    $body = kvl_body();
    $botId = trim((string)($body['botId'] ?? $body['id'] ?? ''));
    $token = trim((string)($body['token'] ?? ''));
    $chatId = trim((string)($body['chatId'] ?? ''));
    if ($botId === '' || $token === '' || $chatId === '') kvl_fail('Bot ID, token and chat ID required', 422);

    $webhook = kvl_bot_webhook_url($botId);
    $res = kvl_http_json('https://api.telegram.org/bot' . $token . '/setWebhook', [
        'url' => $webhook,
        'drop_pending_updates' => true,
        'allowed_updates' => ['message'],
    ]);
    if (empty($res['ok'])) {
        $desc = $res['data']['description'] ?? $res['error'] ?? 'Telegram API error';
        kvl_fail('Bot connect failed: ' . $desc, 422);
    }
    kvl_json(['ok' => true, 'webhook' => $webhook]);
}

function kvl_bot_send(string $token, $chatId, string $text): void
{
    @kvl_http_json('https://api.telegram.org/bot' . $token . '/sendMessage', [
        'chat_id' => $chatId,
        'text' => $text,
    ]);
}

function kvl_bot_find_user_by_tg(string $tgId): ?array
{
    $st = kvl_db()->prepare("SELECT * FROM kvl_users WHERE telegram_chat_id = ? LIMIT 1");
    try {
        $st->execute([$tgId]);
        $u = $st->fetch();
        return $u ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function kvl_bot_owner_user(): ?array
{
    $st = kvl_db()->prepare("SELECT * FROM kvl_users WHERE role='owner' ORDER BY id ASC LIMIT 1");
    $st->execute();
    $u = $st->fetch();
    return $u ?: null;
}

function kvl_bot_make_key(array $user, int $hours, int $maxDevices, string $game = 'BGMI'): array
{
    $pdo = kvl_db();
    $plans = [];
    foreach ($pdo->query('SELECT * FROM kvl_plans ORDER BY sort_order ASC, id ASC') as $p) $plans[] = $p;
    $plan = null;
    foreach ($plans as $p) { if ((int)$p['hours'] === $hours) { $plan = $p; break; } }
    $label = $plan ? (string)$plan['label'] : ($hours . 'H');
    $per = $plan ? (int)$plan['per'] : 0;
    $cost = $per * max(1, $maxDevices);

    // deduct balance for non-owner
    if (($user['role'] ?? '') !== 'owner') {
        $saldo = (int)($user['saldo'] ?? 0);
        if ($cost > 0 && $saldo < $cost) {
            return ['ok' => false, 'error' => 'LOW BALANCE. NEED $' . $cost . ', YOU HAVE $' . $saldo];
        }
        if ($cost > 0) {
            $pdo->prepare('UPDATE kvl_users SET saldo = saldo - ? WHERE id = ?')->execute([$cost, (int)$user['id']]);
        }
    }

    $prefix = 'KAM';
    $settings = [];
    foreach ($pdo->query('SELECT skey,svalue FROM kvl_settings') as $row) $settings[(string)$row['skey']] = (string)$row['svalue'];
    $brand = strtoupper(trim((string)($settings['brand'] ?? 'KAMLESH')));
    $prefix = preg_replace('/[^A-Z0-9]/', '', $brand);
    $prefix = substr($prefix !== '' ? $prefix : 'KAM', 0, 4);
    $code = $prefix . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2)));
    $now = gmdate('c');
    $expires = $hours > 0 ? gmdate('c', time() + ($hours * 3600)) : null;
    $id = (int)(microtime(true) * 1000) + random_int(1,999);

    $pdo->prepare('INSERT INTO kvl_keys (id, code, game, plan_label, devices, max_devices, status, created_label, owner_id, expires_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?, ?,?,?,?,?)')
        ->execute([$id, $code, $game, $label, 0, max(1,$maxDevices), 'unused', 'Just now', (int)$user['id'], $expires, $now, $now]);

    return ['ok' => true, 'code' => $code, 'plan' => $label, 'devices' => max(1,$maxDevices), 'expires' => $expires, 'cost' => $cost];
}

function kvl_bot_parse_hours(string $text): ?int
{
    $t = strtolower($text);
    if (preg_match('/(\d+)\s*(hour|hr|h)\b/', $t, $m)) return (int)$m[1];
    if (preg_match('/(\d+)\s*(day|din|d)\b/u', $t, $m)) return (int)$m[1] * 24;
    if (preg_match('/(\d+)\s*(week|hafta|w)\b/u', $t, $m)) return (int)$m[1] * 168;
    if (preg_match('/(\d+)\s*(month|mahina|m)\b/u', $t, $m)) return (int)$m[1] * 720;
    if (preg_match('/\b(1d|1day)\b/', $t)) return 24;
    return null;
}

function kvl_bot_parse_devices(string $text): int
{
    $t = strtolower($text);
    if (preg_match('/(\d+)\s*(device|devices|user|users|log|logo)\b/', $t, $m)) return max(1, (int)$m[1]);
    return 1;
}

function kvl_bot_webhook(): void
{
    $body = kvl_body();
    $msg = $body['message'] ?? null;
    if (!is_array($msg)) { kvl_json(['ok' => true]); return; }

    $botId = trim((string)($_GET['bot_id'] ?? ''));
    $text = trim((string)($msg['text'] ?? ''));
    $from = $msg['from'] ?? [];
    $fromId = (string)($from['id'] ?? '');
    $fromName = trim(((string)($from['first_name'] ?? '')) . ' ' . ((string)($from['last_name'] ?? '')));
    $username = (string)($from['username'] ?? '');
    $chatId = (string)(($msg['chat'] ?? [])['id'] ?? $fromId);

    $pdo = kvl_db();
    $st = $pdo->prepare("SELECT svalue FROM kvl_settings WHERE skey='bots' LIMIT 1");
    $st->execute();
    $bots = json_decode((string)($st->fetchColumn() ?: '[]'), true);
    if (!is_array($bots)) $bots = [];

    $bot = null;
    foreach ($bots as $b) {
        if (!is_array($b)) continue;
        if ($botId !== '' && (string)($b['id'] ?? '') === $botId) { $bot = $b; break; }
    }
    if ($bot === null) {
        foreach ($bots as $b) {
            if (is_array($b) && ($b['status'] ?? 'active') === 'active') { $bot = $b; break; }
        }
    }
    if (!is_array($bot) || ($bot['status'] ?? 'active') !== 'active') { kvl_json(['ok' => true]); return; }

    $token = trim((string)($bot['token'] ?? ''));
    $ownerChat = trim((string)($bot['chatId'] ?? ''));
    if ($token === '' || $ownerChat === '') { kvl_json(['ok' => true]); return; }

    $isOwnerChat = ($ownerChat !== '' && (string)$chatId === (string)$ownerChat);
    $lower = strtolower(trim($text));

    // Owner commands
    if ($isOwnerChat) {
        if ($lower === '/start' || $lower === '/help') {
            kvl_bot_send($token, $chatId, "KAMLESH VIP BOT\n\n/id - YOUR CHAT ID\n/key 24h 1 - GENERATE KEY\n/gen 1 day 1 device - GENERATE KEY\n/balance - BALANCE\n/prices - PLANS");
            kvl_json(['ok' => true]); return;
        }
        if ($lower === '/id') {
            kvl_bot_send($token, $chatId, "CHAT ID: " . $chatId);
            kvl_json(['ok' => true]); return;
        }
        if ($lower === '/prices') {
            $lines = ["PRICES:"];
            foreach ($pdo->query('SELECT * FROM kvl_plans ORDER BY sort_order ASC, id ASC') as $p) {
                $lines[] = ($p['label'] ?? '') . " - $" . ($p['per'] ?? 0) . " / DEVICE";
            }
            kvl_bot_send($token, $chatId, implode("\n", $lines));
            kvl_json(['ok' => true]); return;
        }
        if ($lower === '/balance') {
            $u = kvl_bot_owner_user();
            $bal = $u ? (($u['role']==='owner') ? 'UNLIMITED' : ('$'.(int)$u['saldo'])) : 'N/A';
            kvl_bot_send($token, $chatId, "BALANCE: " . $bal);
            kvl_json(['ok' => true]); return;
        }
        if (preg_match('/^\/(key|gen)\b/i', $text) || preg_match('/\b(key|generate|nikal|bana)\b/i', $text) || (kvl_bot_parse_hours($text) !== null && preg_match('/\b(key|device|din|day|hour|logo|user)\b/i', $text))) {
            $hours = kvl_bot_parse_hours($text);
            if ($hours === null) {
                // default 1 day
                if (preg_match('/^\/(key|gen)\s*$/i', trim($text))) $hours = 24;
            }
            if ($hours === null) {
                kvl_bot_send($token, $chatId, "USE: /key 1 day 1 device\nEXAMPLE: /key 24h 1");
                kvl_json(['ok' => true]); return;
            }
            $devices = kvl_bot_parse_devices($text);
            $owner = kvl_bot_owner_user();
            if (!$owner) { kvl_bot_send($token, $chatId, "OWNER USER NOT FOUND"); kvl_json(['ok'=>true]); return; }
            $res = kvl_bot_make_key($owner, $hours, $devices, 'BGMI');
            if (!empty($res['ok'])) {
                kvl_bot_send($token, $chatId, "✅ KEY GENERATED\n\nKEY: " . $res['code'] . "\nPLAN: " . $res['plan'] . "\nDEVICES: " . $res['devices'] . "\nCOST: $" . $res['cost'] . "\nEXPIRES: " . ($res['expires'] ?: 'LIFETIME'));
            } else {
                kvl_bot_send($token, $chatId, "❌ " . ($res['error'] ?? 'FAILED'));
            }
            kvl_json(['ok' => true]); return;
        }

        // owner plain message - no forward loop
        kvl_bot_send($token, $chatId, "COMMAND NOT FOUND. USE /key 1 day 1 device");
        kvl_json(['ok' => true]); return;
    }

    // Normal user messages
    if ($lower === '/start') {
        kvl_bot_send($token, $chatId, "WELCOME! SEND YOUR MESSAGE.");
        // notify owner
        if ($ownerChat !== '') {
            kvl_bot_send($token, $ownerChat, "📩 NEW BOT USER /START\n\nFROM: " . ($fromName ?: 'User') . ($username ? " (@$username)" : "") . "\nID: " . $fromId);
        }
        kvl_json(['ok' => true]); return;
    }
    if ($lower === '/id') {
        kvl_bot_send($token, $chatId, "CHAT ID: " . $chatId);
        kvl_json(['ok' => true]); return;
    }

    // forward to owner
    kvl_bot_send($token, $chatId, "✅ MESSAGE RECEIVED. OWNER WILL REPLY SOON.");
    if ($ownerChat !== '') {
        $ownerText = "📩 NEW BOT MESSAGE\n\nFROM: " . ($fromName ?: 'User') . ($username ? " (@$username)" : "") . "\nID: " . $fromId . "\nBOT: " . (string)($bot['name'] ?? '') . "\n\nMESSAGE:\n" . ($text !== '' ? $text : '[non-text message]');
        kvl_bot_send($token, $ownerChat, $ownerText);
    }

    kvl_json(['ok' => true]);
}

/* ------------------------------ loader API ------------------------------ */

function kvl_loader_check(): void
{
    $secret = (string) (getenv('LOADER_API_KEY') ?: '');
    if ($secret !== '') {
        $given = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
        if ($given === '' || !hash_equals($secret, $given)) {
            kvl_fail('Invalid API key', 401);
        }
    }

    $code = strtoupper(kvl_str($_GET['key'] ?? '', 80));
    if ($code === '') {
        kvl_fail('key parameter required', 422);
    }

    $st = kvl_db()->prepare('SELECT * FROM kvl_keys WHERE code = ? LIMIT 1');
    $st->execute([$code]);
    $key = $st->fetch();

    if (!$key) {
        kvl_json(['ok' => true, 'valid' => false, 'reason' => 'not_found']);
    }

    $expired = $key['expires_at'] !== null && strtotime((string) $key['expires_at']) < time();
    $valid = (string) $key['status'] !== 'expired' && !$expired;

    kvl_json([
        'ok'      => true,
        'valid'   => $valid,
        'reason'  => $valid ? 'ok' : 'expired',
        'key'     => [
            'code'       => (string) $key['code'],
            'game'       => (string) $key['game'],
            'plan'       => (string) $key['plan_label'],
            'status'     => (string) $key['status'],
            'devices'    => (int) $key['devices'],
            'maxDevices' => (int) $key['max_devices'],
            'expiresAt'  => $key['expires_at'],
        ],
    ]);
}
