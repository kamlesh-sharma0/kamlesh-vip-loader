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

function kvl_bot_send(string $token, $chatId, string $text, array $extra = []): void
{
    $payload = array_merge([
        'chat_id' => $chatId,
        'text' => $text,
    ], $extra);
    @kvl_http_json('https://api.telegram.org/bot' . $token . '/sendMessage', $payload);
}

function kvl_bot_owner_user(): ?array
{
    $st = kvl_db()->prepare("SELECT * FROM kvl_users WHERE role='owner' ORDER BY id ASC LIMIT 1");
    $st->execute();
    $u = $st->fetch();
    return $u ?: null;
}

function kvl_bot_settings(): array
{
    $settings = [];
    foreach (kvl_db()->query('SELECT skey,svalue FROM kvl_settings') as $row) $settings[(string)$row['skey']] = (string)$row['svalue'];
    return $settings;
}

function kvl_bot_plans(): array
{
    $plans = [];
    foreach (kvl_db()->query('SELECT * FROM kvl_plans ORDER BY sort_order ASC, id ASC') as $p) $plans[] = $p;
    return $plans;
}

function kvl_bot_parse_hours(string $text): ?int
{
    $t = mb_strtolower($text);
    if (preg_match('/(\d+)\s*(hour|hr|hrs|ghanta|ghante|h)\b/u', $t, $m)) return max(1,(int)$m[1]);
    if (preg_match('/(\d+)\s*(day|days|din|d)\b/u', $t, $m)) return max(1,(int)$m[1]) * 24;
    if (preg_match('/(\d+)\s*(week|weeks|hafta|hafte|w)\b/u', $t, $m)) return max(1,(int)$m[1]) * 168;
    if (preg_match('/(\d+)\s*(month|months|mahina|mahine)\b/u', $t, $m)) return max(1,(int)$m[1]) * 720;
    if (preg_match('/\b(\d+)\s*min(ute)?s?\b/u', $t, $m)) return max(1,(int)ceil(((int)$m[1]) / 60));
    // plain formats like "24h"
    if (preg_match('/\b(\d+)\s*h\b/u', $t, $m)) return max(1,(int)$m[1]);
    return null;
}

function kvl_bot_parse_devices(string $text): int
{
    $t = mb_strtolower($text);
    if (preg_match('/(\d+)\s*(device|devices|user|users|log|logo|logon|logos)\b/u', $t, $m)) return max(1, (int)$m[1]);
    return 1;
}

function kvl_bot_find_plan_by_hours(int $hours): ?array
{
    foreach (kvl_bot_plans() as $p) {
        if ((int)$p['hours'] === $hours) return $p;
    }
    return null;
}

function kvl_bot_fmt_money($n): string { return '$' . number_format((float)$n, 0, '.', ','); }

function kvl_bot_make_key(array $user, int $hours, int $maxDevices, string $game = 'BGMI'): array
{
    $pdo = kvl_db();
    $plan = kvl_bot_find_plan_by_hours($hours);
    $label = $plan ? (string)$plan['label'] : ($hours . 'H');
    $per = $plan ? (int)$plan['per'] : 0;
    $cost = $per * max(1, $maxDevices);

    if (($user['role'] ?? '') !== 'owner') {
        $saldo = (int)($user['saldo'] ?? 0);
        if ($cost > 0 && $saldo < $cost) {
            return ['ok' => false, 'error' => "LOW BALANCE\nNEED: " . kvl_bot_fmt_money($cost) . "\nYOUR BALANCE: " . kvl_bot_fmt_money($saldo)];
        }
        if ($cost > 0) {
            $pdo->prepare('UPDATE kvl_users SET saldo = saldo - ? WHERE id = ?')->execute([$cost, (int)$user['id']]);
        }
    } else {
        $cost = 0;
    }

    $settings = kvl_bot_settings();
    $brand = strtoupper(trim((string)($settings['brand'] ?? 'KAMLESH')));
    $prefix = preg_replace('/[^A-Z0-9]/', '', $brand);
    $prefix = substr($prefix !== '' ? $prefix : 'KAM', 0, 4);
    $code = $prefix . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2)));
    $now = gmdate('c');
    $expires = $hours > 0 ? gmdate('c', time() + ($hours * 3600)) : null;
    $id = (int)(microtime(true) * 1000) + random_int(1,999);

    $pdo->prepare('INSERT INTO kvl_keys (id, code, game, plan_label, devices, max_devices, status, created_label, owner_id, expires_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?, ?,?,?,?,?)')
        ->execute([$id, $code, $game, $label, 0, max(1,$maxDevices), 'unused', 'Just now', (int)$user['id'], $expires, $now, $now]);

    return ['ok' => true, 'code' => $code, 'plan' => $label, 'devices' => max(1,$maxDevices), 'expires' => $expires, 'cost' => $cost, 'hours' => $hours];
}

function kvl_bot_is_key_request(string $text): bool
{
    $t = mb_strtolower($text);
    if (preg_match('/^\/(key|gen)\b/u', $t)) return true;
    $hasKey = preg_match('/\b(key|generate|nikal|bana|banado|chahiye)\b/u', $t);
    $hasTime = kvl_bot_parse_hours($text) !== null || preg_match('/\b(lifetime|life time)\b/u', $t);
    return (bool)($hasKey && $hasTime);
}

function kvl_bot_help_text(): string
{
    return "🤖 KAMLESH VIP BOT\n\nCOMMANDS:\n/id - YOUR CHAT ID\n/prices - PRICE LIST\n/balance - YOUR BALANCE\n/key 1 day 1 device - GENERATE KEY\n/gen 24h 2 - GENERATE KEY\n/mykeys - LAST KEYS\n\nEXAMPLE:\n1 din ka key 2 device\n24 hour 1 user key";
}

function kvl_bot_prices_text(): string
{
    $lines = ["💵 PRICE LIST", ""];
    $plans = kvl_bot_plans();
    if (!$plans) { $lines[] = "NO PLANS FOUND"; }
    foreach ($plans as $p) {
        $lines[] = ($p['label'] ?? '') . " - " . kvl_bot_fmt_money((int)($p['per'] ?? 0)) . " / DEVICE";
    }
    $lines[] = "";
    $lines[] = "OWNER: @KAMLESHMODZZ";
    return implode("\n", $lines);
}

function kvl_bot_webhook(): void
{
    $body = kvl_body();
    $msg = $body['message'] ?? null;
    if (!is_array($msg)) { kvl_json(['ok' => true]); return; }

    $botId = trim((string)($_GET['bot_id'] ?? ''));
    $text = trim((string)($msg['text'] ?? $msg['caption'] ?? ''));
    $from = $msg['from'] ?? [];
    $fromId = (string)($from['id'] ?? '');
    $fromName = trim(((string)($from['first_name'] ?? '')) . ' ' . ((string)($from['last_name'] ?? '')));
    $username = (string)($from['username'] ?? '');
    $chat = $msg['chat'] ?? [];
    $chatId = (string)($chat['id'] ?? $fromId);
    $chatType = (string)($chat['type'] ?? 'private');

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
    $lower = mb_strtolower(trim($text));

    // Forward non-owner incoming messages to owner (copy style summary)
    if (!$isOwnerChat && $chatType === 'private' && $text !== '') {
        $ownerText = "📩 NEW BOT MESSAGE\n\nFROM: " . ($fromName ?: 'User') . ($username ? " (@$username)" : "") . "\nID: " . $fromId . "\nBOT: " . (string)($bot['name'] ?? '') . "\n\nMESSAGE:\n" . mb_substr($text, 0, 1000);
        kvl_bot_send($token, $ownerChat, $ownerText);
    }

    // ignore group chats except /id? keep simple
    if ($chatType !== 'private') { kvl_json(['ok' => true]); return; }
    if (trim($text) === '') { kvl_json(['ok' => true]); return; }

    // Common commands
    if ($lower === '/start' || $lower === '/help' || $lower === 'menu' || $lower === 'help') {
        kvl_bot_send($token, $chatId, kvl_bot_help_text());
        kvl_json(['ok' => true]); return;
    }
    if ($lower === '/id' || $lower === 'id') {
        kvl_bot_send($token, $chatId, "CHAT ID: " . $chatId);
        kvl_json(['ok' => true]); return;
    }
    if ($lower === '/prices' || $lower === 'price' || $lower === 'prices') {
        kvl_bot_send($token, $chatId, kvl_bot_prices_text());
        kvl_json(['ok' => true]); return;
    }
    if ($lower === '/balance' || $lower === 'balance' || $lower === 'bal') {
        if ($isOwnerChat) {
            kvl_bot_send($token, $chatId, "BALANCE: UNLIMITED");
        } else {
            // normal user has no linked panel account by telegram; show message
            kvl_bot_send($token, $chatId, "BALANCE: CONTACT OWNER\n@KAMLESHMODZZ");
        }
        kvl_json(['ok' => true]); return;
    }
    if ($lower === '/mykeys') {
        $owner = kvl_bot_owner_user();
        $uid = $isOwnerChat ? (int)($owner['id'] ?? 0) : 0;
        if ($uid <= 0) { kvl_bot_send($token, $chatId, "NO KEYS FOUND"); kvl_json(['ok'=>true]); return; }
        $st2 = $pdo->prepare('SELECT code, plan_label, status, expires_at FROM kvl_keys WHERE owner_id = ? ORDER BY id DESC LIMIT 10');
        $st2->execute([$uid]);
        $rows = $st2->fetchAll();
        if (!$rows) { kvl_bot_send($token, $chatId, "NO KEYS FOUND"); kvl_json(['ok'=>true]); return; }
        $lines = ["🗝 MY KEYS", ""];
        foreach ($rows as $r) {
            $lines[] = ($r['code'] ?? '') . " | " . ($r['plan_label'] ?? '') . " | " . strtoupper((string)($r['status'] ?? ''));
        }
        kvl_bot_send($token, $chatId, implode("\n", $lines));
        kvl_json(['ok' => true]); return;
    }

    // Key generation
    if (kvl_bot_is_key_request($text) || preg_match('/\b(\d+)\s*(day|din|hour|hr|h|week|month)\b/u', $lower)) {
        $hours = kvl_bot_parse_hours($text);
        if ($hours === null && preg_match('/^\/(key|gen)\s*$/i', trim($text))) $hours = 24;
        if ($hours === null) {
            // if they said "key" but no time
            if (preg_match('/\b(key|generate|nikal|bana)\b/u', $lower)) {
                kvl_bot_send($token, $chatId, "FORMAT: /key 1 day 1 device\nEXAMPLE: 1 din 2 device key");
                kvl_json(['ok' => true]); return;
            }
        } else {
            $devices = kvl_bot_parse_devices($text);
            $owner = kvl_bot_owner_user();
            if (!$owner) { kvl_bot_send($token, $chatId, "OWNER USER NOT FOUND"); kvl_json(['ok'=>true]); return; }

            // Only owner chat can generate from panel balance/owner account for now
            if (!$isOwnerChat) {
                kvl_bot_send($token, $chatId, "❌ KEY GENERATE SIRF OWNER KAR SAKTA HAI.\nCONTACT: @KAMLESHMODZZ");
                kvl_json(['ok' => true]); return;
            }

            $res = kvl_bot_make_key($owner, $hours, $devices, 'BGMI');
            if (!empty($res['ok'])) {
                $msgOut = "✅ KEY GENERATED\n\nKEY: " . $res['code'] . "\nPLAN: " . $res['plan'] . "\nDEVICES: " . $res['devices'] . "\nCOST: " . kvl_bot_fmt_money($res['cost']) . "\nEXPIRES: " . ($res['expires'] ? $res['expires'] : 'LIFETIME');
                kvl_bot_send($token, $chatId, $msgOut);
            } else {
                kvl_bot_send($token, $chatId, "❌ " . ($res['error'] ?? 'FAILED'));
            }
            kvl_json(['ok' => true]); return;
        }
    }

    // Owner plain text fallback
    if ($isOwnerChat) {
        kvl_bot_send($token, $chatId, "❓ SAMJH NAHI AAYA\n\n" . kvl_bot_help_text());
        kvl_json(['ok' => true]); return;
    }

    // Normal user fallback (already forwarded)
    kvl_bot_send($token, $chatId, "✅ MESSAGE RECEIVED. OWNER WILL REPLY SOON.");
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
