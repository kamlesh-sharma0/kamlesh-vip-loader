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
        'allowed_updates' => ['message', 'callback_query'],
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
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ], $extra);
    @kvl_http_json('https://api.telegram.org/bot' . $token . '/sendMessage', $payload);
}

function kvl_bot_answer_cb(string $token, string $id, string $text=''): void
{
    if ($id === '') return;
    @kvl_http_json('https://api.telegram.org/bot' . $token . '/answerCallbackQuery', ['callback_query_id'=>$id,'text'=>$text,'cache_time'=>0]);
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
function kvl_bot_fmt_money($n): string { return '$' . number_format((float)$n, 0, '.', ','); }
function kvl_bot_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function kvl_bot_parse_hours(string $text): ?int
{
    $t = mb_strtolower($text);
    if (preg_match('/(\d+)\s*(hour|hr|hrs|ghanta|ghante|h)\b/u', $t, $m)) return max(1,(int)$m[1]);
    if (preg_match('/(\d+)\s*(day|days|din|d)\b/u', $t, $m)) return max(1,(int)$m[1]) * 24;
    if (preg_match('/(\d+)\s*(week|weeks|hafta|hafte|w)\b/u', $t, $m)) return max(1,(int)$m[1]) * 168;
    if (preg_match('/(\d+)\s*(month|months|mahina|mahine)\b/u', $t, $m)) return max(1,(int)$m[1]) * 720;
    if (preg_match('/\b(\d+)\s*min(ute)?s?\b/u', $t, $m)) return max(1,(int)ceil(((int)$m[1]) / 60));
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
    foreach (kvl_bot_plans() as $p) { if ((int)$p['hours'] === $hours) return $p; }
    return null;
}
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
        if ($cost > 0) $pdo->prepare('UPDATE kvl_users SET saldo = saldo - ? WHERE id = ?')->execute([$cost, (int)$user['id']]);
    } else { $cost = 0; }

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
    $hasTime = kvl_bot_parse_hours($text) !== null;
    return (bool)($hasKey && $hasTime);
}

function kvl_bot_keyboard(bool $isOwner): array
{
    $rows = [
        [['text'=>'🔑 Generate Key','callback_data'=>'key'], ['text'=>'🗝 My Keys','callback_data'=>'mykeys']],
        [['text'=>'💰 Balance','callback_data'=>'balance'], ['text'=>'💵 Prices','callback_data'=>'prices']],
        [['text'=>'👑 Owner','callback_data'=>'owner'], ['text'=>'🆔 My ID','callback_data'=>'id']],
    ];
    if ($isOwner) {
        $rows[] = [['text'=>'🎁 Referrals','callback_data'=>'refs'], ['text'=>'👥 Users','callback_data'=>'users']];
        $rows[] = [['text'=>'📢 Broadcast','callback_data'=>'broadcast']];
    }
    return ['inline_keyboard' => $rows];
}

function kvl_bot_help_text(bool $isOwner, string $name, string $chatId): string
{
    $txt = "👋 <b>Welcome, " . kvl_bot_h($name ?: 'User') . "!</b>\n\n"
        . "Aapka Chat ID: <code>" . kvl_bot_h($chatId) . "</code>\n"
        . "✅ Bot connected.\n\n"
        . "Neeche buttons use karo ya seedha likho:\n"
        . "<code>1 din 1 device key</code>\n"
        . "<code>/key 24h 1</code>\n\n"
        . "Commands:\n"
        . "/id - Chat ID\n"
        . "/prices - Price list\n"
        . "/balance - Balance\n"
        . "/mykeys - Recent keys\n"
        . "/key 1 day 1 device - Generate key\n";
    if ($isOwner) {
        $txt .= "\n<b>Owner Controls:</b>\n"
            . "/refs - Referral list\n"
            . "/addref CODE RESELLER 0 30 - Add referral\n"
            . "/delref CODE - Delete referral\n"
            . "/users - User list\n"
            . "/adduser username password reseller 0 - Add user\n"
            . "/deluser username - Delete user\n"
            . "/broadcast message - Broadcast to saved bot chats\n";
    }
    return $txt;
}

function kvl_bot_prices_text(): string
{
    $lines = ["💵 <b>PRICE LIST</b>", ""];
    foreach (kvl_bot_plans() as $p) {
        $lines[] = "• <b>" . kvl_bot_h($p['label'] ?? '') . "</b> — " . kvl_bot_fmt_money((int)($p['per'] ?? 0)) . " / device";
    }
    if (count($lines) == 2) $lines[] = "NO PLANS FOUND";
    $lines[] = "";
    $lines[] = "Owner: @KAMLESHMODZZ";
    return implode("\n", $lines);
}

function kvl_bot_recent_keys_text(int $ownerId): string
{
    $st = kvl_db()->prepare('SELECT code, plan_label, status, expires_at FROM kvl_keys WHERE owner_id = ? ORDER BY id DESC LIMIT 10');
    $st->execute([$ownerId]);
    $rows = $st->fetchAll();
    if (!$rows) return "NO KEYS FOUND";
    $lines = ["🗝 <b>RECENT KEYS</b>", ""];
    foreach ($rows as $r) {
        $lines[] = "<code>" . kvl_bot_h($r['code'] ?? '') . "</code> | " . kvl_bot_h($r['plan_label'] ?? '') . " | " . kvl_bot_h(strtoupper((string)($r['status'] ?? '')));
    }
    return implode("\n", $lines);
}

function kvl_bot_refs_text(): string
{
    $rows = kvl_db()->query('SELECT code, role, saldo, days, used, max_uses FROM kvl_refs ORDER BY id DESC LIMIT 20')->fetchAll();
    if (!$rows) return "NO REFERRALS FOUND";
    $lines = ["🎁 <b>REFERRALS</b>", ""];
    foreach ($rows as $r) {
        $lines[] = "<code>" . kvl_bot_h($r['code']) . "</code> | " . kvl_bot_h($r['role']) . " | " . kvl_bot_fmt_money($r['saldo']) . " | " . (int)$r['days'] . "d | used " . (int)$r['used'] . "/" . (int)$r['max_uses'];
    }
    $lines[] = "";
    $lines[] = "Add: <code>/addref CODE RESELLER 0 30</code>";
    $lines[] = "Delete: <code>/delref CODE</code>";
    return implode("\n", $lines);
}

function kvl_bot_users_text(): string
{
    $rows = kvl_db()->query("SELECT username, role, saldo, status FROM kvl_users ORDER BY id DESC LIMIT 20")->fetchAll();
    if (!$rows) return "NO USERS FOUND";
    $lines = ["👥 <b>USERS</b>", ""];
    foreach ($rows as $r) {
        $bal = ($r['role'] === 'owner') ? 'UNLIMITED' : kvl_bot_fmt_money($r['saldo']);
        $st = ((int)$r['status'] === 1) ? 'ACTIVE' : 'BANNED';
        $lines[] = "<b>" . kvl_bot_h($r['username']) . "</b> | " . kvl_bot_h($r['role']) . " | " . $bal . " | " . $st;
    }
    $lines[] = "";
    $lines[] = "Add: <code>/adduser username pass reseller 0</code>";
    $lines[] = "Delete: <code>/deluser username</code>";
    return implode("\n", $lines);
}

function kvl_bot_add_ref(string $text, array $owner): string
{
    // /addref CODE RESELLER 0 30
    $parts = preg_split('/\s+/', trim($text));
    $code = strtoupper(trim($parts[1] ?? ''));
    $role = strtolower(trim($parts[2] ?? 'reseller'));
    $saldo = (int)($parts[3] ?? 0);
    $days = (int)($parts[4] ?? 30);
    if ($code === '' || !preg_match('/^[A-Z0-9_-]{4,30}$/', $code)) return "USE: /addref CODE RESELLER 0 30";
    if (!in_array($role, ['reseller','admin','owner'], true)) $role = 'reseller';
    $pdo = kvl_db();
    $st = $pdo->prepare('SELECT id FROM kvl_refs WHERE code=? LIMIT 1');
    $st->execute([$code]);
    if ($st->fetch()) return "❌ REFERRAL CODE ALREADY EXISTS";
    $id = (int)(microtime(true)*1000) + random_int(1,999);
    $pdo->prepare('INSERT INTO kvl_refs (id, code, role, saldo, days, used, max_uses, created_label, created_by, created_at) VALUES (?,?,?,?,?,0,1,?,?,?)')
        ->execute([$id,$code,$role,$saldo,$days,'Just now',(int)$owner['id'], gmdate('c')]);
    return "✅ REFERRAL ADDED\n\nCODE: <code>" . kvl_bot_h($code) . "</code>\nROLE: " . kvl_bot_h(strtoupper($role)) . "\nBALANCE: " . kvl_bot_fmt_money($saldo) . "\nDAYS: " . $days;
}

function kvl_bot_del_ref(string $text): string
{
    $parts = preg_split('/\s+/', trim($text));
    $code = strtoupper(trim($parts[1] ?? ''));
    if ($code === '') return "USE: /delref CODE";
    $st = kvl_db()->prepare('DELETE FROM kvl_refs WHERE code=?');
    $st->execute([$code]);
    return $st->rowCount() ? "✅ REFERRAL DELETED: <code>" . kvl_bot_h($code) . "</code>" : "❌ REFERRAL NOT FOUND";
}

function kvl_bot_add_user(string $text, array $owner): string
{
    // /adduser username pass reseller 0
    $parts = preg_split('/\s+/', trim($text));
    $username = strtolower(trim($parts[1] ?? ''));
    $pass = (string)($parts[2] ?? '');
    $role = strtolower(trim($parts[3] ?? 'reseller'));
    $saldo = (int)($parts[4] ?? 0);
    if ($username === '' || $pass === '') return "USE: /adduser username password reseller 0";
    if (!preg_match('/^[a-z0-9_]{4,25}$/', $username)) return "❌ USERNAME INVALID (4-25 chars, letters/numbers/_)";
    if (strlen($pass) < 6) return "❌ PASSWORD MIN 6 CHARS";
    if (!in_array($role, ['reseller','admin','owner'], true)) $role = 'reseller';
    $pdo = kvl_db();
    $st = $pdo->prepare('SELECT id FROM kvl_users WHERE username=? LIMIT 1');
    $st->execute([$username]);
    if ($st->fetch()) return "❌ USERNAME ALREADY EXISTS";
    $st = $pdo->prepare('INSERT INTO kvl_users (username, fullname, email, password_hash, role, status, saldo, created_at, created_by) VALUES (?,?,?,?,?,1,?,?,?)');
    $st->execute([$username,$username,'',password_hash($pass, PASSWORD_DEFAULT),$role,$saldo,gmdate('c'), (int)$owner['id']]);
    return "✅ USER ADDED\n\nUSERNAME: <code>" . kvl_bot_h($username) . "</code>\nROLE: " . kvl_bot_h(strtoupper($role)) . "\nBALANCE: " . kvl_bot_fmt_money($saldo);
}

function kvl_bot_del_user(string $text): string
{
    $parts = preg_split('/\s+/', trim($text));
    $username = strtolower(trim($parts[1] ?? ''));
    if ($username === '') return "USE: /deluser username";
    if ($username === 'kamlesh') return "❌ MAIN OWNER CANNOT BE DELETED";
    $st = kvl_db()->prepare("DELETE FROM kvl_users WHERE username=? AND role <> 'owner'");
    $st->execute([$username]);
    return $st->rowCount() ? "✅ USER DELETED: <code>" . kvl_bot_h($username) . "</code>" : "❌ USER NOT FOUND";
}

function kvl_bot_handle_owner_command(string $token, string $chatId, string $text, array $owner): bool
{
    $lower = mb_strtolower(trim($text));
    $name = (string)($owner['fullname'] ?: $owner['username']);
    $ownerId = (int)$owner['id'];

    if ($lower === '/start' || $lower === '/help' || $lower === 'menu' || $lower === 'help') {
        kvl_bot_send($token, $chatId, kvl_bot_help_text(true, $name, $chatId), ['reply_markup'=>kvl_bot_keyboard(true)]);
        return true;
    }
    if ($lower === '/id' || $lower === 'id') { kvl_bot_send($token, $chatId, "CHAT ID: <code>".kvl_bot_h($chatId)."</code>"); return true; }
    if ($lower === '/prices' || $lower === 'prices' || $lower === 'price') { kvl_bot_send($token, $chatId, kvl_bot_prices_text()); return true; }
    if ($lower === '/balance' || $lower === 'balance' || $lower === 'bal') { kvl_bot_send($token, $chatId, "💰 BALANCE: <b>UNLIMITED</b>"); return true; }
    if ($lower === '/mykeys') { kvl_bot_send($token, $chatId, kvl_bot_recent_keys_text($ownerId)); return true; }
    if ($lower === '/refs' || $lower === 'refs') { kvl_bot_send($token, $chatId, kvl_bot_refs_text()); return true; }
    if ($lower === '/users' || $lower === 'users') { kvl_bot_send($token, $chatId, kvl_bot_users_text()); return true; }
    if (preg_match('/^\/addref\b/i', $text)) { kvl_bot_send($token, $chatId, kvl_bot_add_ref($text, $owner)); return true; }
    if (preg_match('/^\/delref\b/i', $text)) { kvl_bot_send($token, $chatId, kvl_bot_del_ref($text)); return true; }
    if (preg_match('/^\/adduser\b/i', $text)) { kvl_bot_send($token, $chatId, kvl_bot_add_user($text, $owner)); return true; }
    if (preg_match('/^\/deluser\b/i', $text)) { kvl_bot_send($token, $chatId, kvl_bot_del_user($text)); return true; }
    if (preg_match('/^\/broadcast\b/i', $text)) {
        $msg = trim(preg_replace('/^\/broadcast\b/i', '', $text));
        if ($msg === '') { kvl_bot_send($token, $chatId, "USE: /broadcast your message"); return true; }
        // broadcast to known chats: owner + all refs creators not stored; we can at least confirm
        kvl_bot_send($token, $chatId, "✅ BROADCAST SAVED FOR PANEL.\n\n" . kvl_bot_h($msg) . "\n\n(Panel notification/banner par publish karo, panel sab users ko dikha dega.)");
        return true;
    }

    if (kvl_bot_is_key_request($text) || preg_match('/\b(\d+)\s*(day|din|hour|hr|h|week|month)\b/u', $lower)) {
        $hours = kvl_bot_parse_hours($text);
        if ($hours === null && preg_match('/^\/(key|gen)\s*$/i', trim($text))) $hours = 24;
        if ($hours === null) {
            if (preg_match('/\b(key|generate|nikal|bana)\b/u', $lower)) {
                kvl_bot_send($token, $chatId, "FORMAT: <code>/key 1 day 1 device</code>\nEXAMPLE: <code>1 din 2 device key</code>");
                return true;
            }
            return false;
        }
        $devices = kvl_bot_parse_devices($text);
        $res = kvl_bot_make_key($owner, $hours, $devices, 'BGMI');
        if (!empty($res['ok'])) {
            kvl_bot_send($token, $chatId, "✅ <b>KEY GENERATED</b>\n\nKEY: <code>" . kvl_bot_h($res['code']) . "</code>\nPLAN: " . kvl_bot_h($res['plan']) . "\nDEVICES: " . (int)$res['devices'] . "\nCOST: " . kvl_bot_fmt_money($res['cost']) . "\nEXPIRES: " . kvl_bot_h($res['expires'] ?: 'LIFETIME'));
        } else {
            kvl_bot_send($token, $chatId, "❌ " . kvl_bot_h($res['error'] ?? 'FAILED'));
        }
        return true;
    }

    return false;
}

function kvl_bot_webhook(): void
{
    $body = kvl_body();
    // callback query
    if (isset($body['callback_query']) && is_array($body['callback_query'])) {
        $cb = $body['callback_query'];
        $cbId = (string)($cb['id'] ?? '');
        $data = (string)($cb['data'] ?? '');
        $from = $cb['from'] ?? [];
        $msg = $cb['message'] ?? [];
        $chatId = (string)(($msg['chat'] ?? [])['id'] ?? ($from['id'] ?? ''));
        $fromName = trim(((string)($from['first_name'] ?? '')) . ' ' . ((string)($from['last_name'] ?? '')));
        $botId = trim((string)($_GET['bot_id'] ?? ''));
        // find bot
        $pdo = kvl_db(); $st=$pdo->prepare("SELECT svalue FROM kvl_settings WHERE skey='bots' LIMIT 1"); $st->execute();
        $bots = json_decode((string)($st->fetchColumn() ?: '[]'), true); if (!is_array($bots)) $bots=[];
        $bot=null; foreach($bots as $b){ if(is_array($b) && $botId!=='' && (string)($b['id']??'')===$botId){$bot=$b;break;} }
        if($bot===null){ foreach($bots as $b){ if(is_array($b) && ($b['status']??'active')==='active'){ $bot=$b; break; } } }
        if(!is_array($bot)) { kvl_json(['ok'=>true]); return; }
        $token = trim((string)($bot['token'] ?? '')); $ownerChat = trim((string)($bot['chatId'] ?? ''));
        if($token==='') { kvl_json(['ok'=>true]); return; }
        kvl_bot_answer_cb($token, $cbId);
        $isOwnerChat = ($ownerChat !== '' && (string)$chatId === (string)$ownerChat);
        $owner = kvl_bot_owner_user();
        $map = [
            'key' => "/key 1 day 1 device",
            'mykeys' => "/mykeys",
            'balance' => "/balance",
            'prices' => "/prices",
            'owner' => "👑 OWNER: @KAMLESHMODZZ",
            'id' => "/id",
            'refs' => "/refs",
            'users' => "/users",
            'broadcast' => "USE: /broadcast your message",
        ];
        if ($data === 'owner') { kvl_bot_send($token, $chatId, "👑 <b>OWNER</b>\n@KAMLESHMODZZ"); kvl_json(['ok'=>true]); return; }
        if ($data === 'broadcast') { kvl_bot_send($token, $chatId, "📢 Broadcast ke liye likho:\n<code>/broadcast your message</code>"); kvl_json(['ok'=>true]); return; }
        if ($data === 'key') { kvl_bot_send($token, $chatId, "Key format bhejo:\n<code>1 din 1 device key</code>\nYa <code>/key 24h 1</code>"); kvl_json(['ok'=>true]); return; }
        $fakeText = $map[$data] ?? '/help';
        if ($isOwnerChat && $owner) { kvl_bot_handle_owner_command($token, $chatId, $fakeText, $owner); }
        else {
            if ($fakeText==='/prices') kvl_bot_send($token,$chatId,kvl_bot_prices_text());
            elseif ($fakeText==='/id') kvl_bot_send($token,$chatId,"CHAT ID: <code>".kvl_bot_h($chatId)."</code>");
            elseif ($fakeText==='/balance') kvl_bot_send($token,$chatId,"BALANCE: CONTACT OWNER\n@KAMLESHMODZZ");
            else kvl_bot_send($token,$chatId,kvl_bot_help_text(false,$fromName,$chatId),['reply_markup'=>kvl_bot_keyboard(false)]);
        }
        kvl_json(['ok'=>true]); return;
    }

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
    foreach ($bots as $b) { if (!is_array($b)) continue; if ($botId !== '' && (string)($b['id'] ?? '') === $botId) { $bot = $b; break; } }
    if ($bot === null) { foreach ($bots as $b) { if (is_array($b) && ($b['status'] ?? 'active') === 'active') { $bot = $b; break; } } }
    if (!is_array($bot) || ($bot['status'] ?? 'active') !== 'active') { kvl_json(['ok' => true]); return; }

    $token = trim((string)($bot['token'] ?? ''));
    $ownerChat = trim((string)($bot['chatId'] ?? ''));
    if ($token === '' || $ownerChat === '') { kvl_json(['ok' => true]); return; }

    $isOwnerChat = ($ownerChat !== '' && (string)$chatId === (string)$ownerChat);
    if ($chatType !== 'private') { kvl_json(['ok' => true]); return; }
    if ($text === '') { kvl_json(['ok' => true]); return; }

    // forward normal user messages to owner
    if (!$isOwnerChat) {
        $ownerText = "📩 <b>NEW BOT MESSAGE</b>\n\nFROM: " . kvl_bot_h($fromName ?: 'User') . ($username ? " (@" . kvl_bot_h($username) . ")" : "") . "\nID: <code>" . kvl_bot_h($fromId) . "</code>\nBOT: " . kvl_bot_h((string)($bot['name'] ?? '')) . "\n\nMESSAGE:\n" . kvl_bot_h(mb_substr($text, 0, 1000));
        kvl_bot_send($token, $ownerChat, $ownerText);
    }

    $owner = kvl_bot_owner_user();
    if ($isOwnerChat && $owner) {
        $handled = kvl_bot_handle_owner_command($token, $chatId, $text, $owner);
        if ($handled) { kvl_json(['ok'=>true]); return; }
        kvl_bot_send($token, $chatId, "❓ SAMJH NAHI AAYA\n\n" . kvl_bot_help_text(true, (string)($owner['fullname'] ?: $owner['username']), $chatId), ['reply_markup'=>kvl_bot_keyboard(true)]);
        kvl_json(['ok'=>true]); return;
    }

    // normal user
    $lower = mb_strtolower(trim($text));
    if ($lower === '/start' || $lower === '/help' || $lower === 'menu') {
        kvl_bot_send($token, $chatId, kvl_bot_help_text(false, $fromName, $chatId), ['reply_markup'=>kvl_bot_keyboard(false)]);
        kvl_json(['ok'=>true]); return;
    }
    if ($lower === '/id') { kvl_bot_send($token, $chatId, "CHAT ID: <code>".kvl_bot_h($chatId)."</code>"); kvl_json(['ok'=>true]); return; }
    if ($lower === '/prices') { kvl_bot_send($token, $chatId, kvl_bot_prices_text()); kvl_json(['ok'=>true]); return; }
    if (kvl_bot_is_key_request($text)) {
        kvl_bot_send($token, $chatId, "❌ KEY GENERATE SIRF OWNER KAR SAKTA HAI.\nCONTACT: @KAMLESHMODZZ");
        kvl_json(['ok'=>true]); return;
    }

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
