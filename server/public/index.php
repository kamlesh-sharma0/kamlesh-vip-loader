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
function kvl_bot_set_setting(string $k, string $v): void
{
    $pdo = kvl_db();
    $st = $pdo->prepare("INSERT INTO kvl_settings (skey,svalue) VALUES (?,?) ON CONFLICT(skey) DO UPDATE SET svalue=excluded.svalue");
    // sqlite has different upsert? our schema uses same style in code elsewhere? check
    try { $st->execute([$k,$v]); }
    catch (Throwable $e) {
        try { $pdo->prepare('DELETE FROM kvl_settings WHERE skey=?')->execute([$k]); } catch(Throwable $e2){}
        $pdo->prepare('INSERT INTO kvl_settings (skey,svalue) VALUES (?,?)')->execute([$k,$v]);
    }
}
function kvl_bot_get_json_setting(string $k, $default) {
    $s = kvl_bot_settings();
    $v = json_decode((string)($s[$k] ?? ''), true);
    return is_array($v) ? $v : $default;
}
function kvl_bot_save_json_setting(string $k, $v): void { kvl_bot_set_setting($k, json_encode($v, JSON_UNESCAPED_UNICODE)); }
function kvl_bot_plans(): array { $plans=[]; foreach (kvl_db()->query('SELECT * FROM kvl_plans ORDER BY sort_order ASC, id ASC') as $p) $plans[]=$p; return $plans; }
function kvl_bot_fmt_money($n): string { return '$' . number_format((float)$n, 0, '.', ','); }
function kvl_bot_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function kvl_bot_parse_hours(string $text): ?int
{
    $t = mb_strtolower($text);
    if (preg_match('/(\d+)\s*(hour|hr|hrs|ghanta|ghante|h)\b/u', $t, $m)) return max(1,(int)$m[1]);
    if (preg_match('/(\d+)\s*(day|days|din|d)\b/u', $t, $m)) return max(1,(int)$m[1]) * 24;
    if (preg_match('/(\d+)\s*(week|weeks|hafta|hafte|w)\b/u', $t, $m)) return max(1,(int)$m[1]) * 168;
    if (preg_match('/(\d+)\s*(month|months|mahina|mahine)\b/u', $t, $m)) return max(1,(int)$m[1]) * 720;
    return null;
}
function kvl_bot_parse_devices(string $text): int
{
    $t = mb_strtolower($text);
    if (preg_match('/(\d+)\s*(device|devices|user|users|log|logo|logon|logos)\b/u', $t, $m)) return max(1, (int)$m[1]);
    return 1;
}
function kvl_bot_find_plan_by_hours(int $hours): ?array { foreach (kvl_bot_plans() as $p) { if ((int)$p['hours']===$hours) return $p; } return null; }

function kvl_bot_make_key(array $user, int $hours, int $maxDevices, string $game = 'BGMI', string $customCode=''): array
{
    $pdo = kvl_db();
    $plan = kvl_bot_find_plan_by_hours($hours);
    $label = $plan ? (string)$plan['label'] : ($hours . 'H');
    $per = $plan ? (int)$plan['per'] : 0;
    $cost = $per * max(1, $maxDevices);
    if (($user['role'] ?? '') !== 'owner') {
        $saldo = (int)($user['saldo'] ?? 0);
        if ($cost > 0 && $saldo < $cost) return ['ok'=>false,'error'=>"LOW BALANCE\nNEED: ".kvl_bot_fmt_money($cost)."\nYOUR BALANCE: ".kvl_bot_fmt_money($saldo)];
        if ($cost > 0) $pdo->prepare('UPDATE kvl_users SET saldo = saldo - ? WHERE id = ?')->execute([$cost,(int)$user['id']]);
    } else { $cost = 0; }

    $settings = kvl_bot_settings();
    $brand = strtoupper(trim((string)($settings['brand'] ?? 'KAMLESH')));
    $prefix = preg_replace('/[^A-Z0-9]/', '', $brand);
    $prefix = substr($prefix !== '' ? $prefix : 'KAM', 0, 4);
    $code = $customCode !== '' ? strtoupper(trim($customCode)) : ($prefix . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2))));
    $code = preg_replace('/[^A-Z0-9_-]/', '', $code);
    if ($code === '') return ['ok'=>false,'error'=>'INVALID KEY CODE'];
    $exists = $pdo->prepare('SELECT id FROM kvl_keys WHERE code=? LIMIT 1'); $exists->execute([$code]);
    if ($exists->fetch()) return ['ok'=>false,'error'=>'KEY CODE ALREADY EXISTS'];

    $now = gmdate('c');
    $expires = $hours > 0 ? gmdate('c', time() + ($hours * 3600)) : null;
    $id = (int)(microtime(true) * 1000) + random_int(1,999);
    $pdo->prepare('INSERT INTO kvl_keys (id, code, game, plan_label, devices, max_devices, status, created_label, owner_id, expires_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?, ?,?,?,?,?)')
        ->execute([$id,$code,$game,$label,0,max(1,$maxDevices),'unused','Just now',(int)$user['id'],$expires,$now,$now]);
    return ['ok'=>true,'code'=>$code,'plan'=>$label,'devices'=>max(1,$maxDevices),'expires'=>$expires,'cost'=>$cost,'hours'=>$hours];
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
        [['text'=>'🔑 Key banao','callback_data'=>'key'], ['text'=>'📋 Meri Keys','callback_data'=>'mykeys']],
        [['text'=>'💰 Balance','callback_data'=>'balance'], ['text'=>'💵 Rate List','callback_data'=>'prices']],
        [['text'=>'✏️ Custom Key','callback_data'=>'customkey'], ['text'=>'✏️ Username','callback_data'=>'setuser']],
        [['text'=>'👑 Owner','callback_data'=>'owner'], ['text'=>'❓ Help','callback_data'=>'help']],
    ];
    if ($isOwner) {
        $rows[] = [['text'=>'🎁 Referral','callback_data'=>'ref'], ['text'=>'👥 Users','callback_data'=>'users']];
        $rows[] = [['text'=>'📢 Broadcast','callback_data'=>'broadcast']];
    }
    return ['inline_keyboard' => $rows];
}

function kvl_bot_help_text(bool $isOwner, string $name, string $chatId): string
{
    $txt = "👋 <b>Welcome, " . kvl_bot_h($name ?: 'User') . "!</b>\n\n"
        . "Aapka Chat ID: <code>" . kvl_bot_h($chatId) . "</code>\n"
        . "✅ Bot account: <b>" . kvl_bot_h($isOwner ? 'OWNER' : 'USER') . "</b>\n\n";
    if ($isOwner) {
        $txt .= "Owner controls: 🎁 Referral, 👥 Users, 📢 Broadcast.\n";
    }
    $txt .= "✏️ Custom key aur username change ke buttons bhi hain.\n\n"
        . "Seedha likho: <code>1 din 1 device key</code>\n"
        . "Ya: <code>/key 24h 1</code>";
    return $txt;
}

function kvl_bot_prices_text(): string
{
    $lines = ["💵 <b>PRICE LIST</b>", ""];
    foreach (kvl_bot_plans() as $p) $lines[] = "• <b>".kvl_bot_h($p['label'] ?? '')."</b> — ".kvl_bot_fmt_money((int)($p['per'] ?? 0))." / device";
    if (count($lines)==2) $lines[] = "NO PLANS FOUND";
    $lines[] = ""; $lines[] = "Owner: @KAMLESHMODZZ";
    return implode("\n", $lines);
}
function kvl_bot_recent_keys_text(int $ownerId): string
{
    $st = kvl_db()->prepare('SELECT code, plan_label, status, expires_at FROM kvl_keys WHERE owner_id = ? ORDER BY id DESC LIMIT 10');
    $st->execute([$ownerId]); $rows = $st->fetchAll();
    if (!$rows) return "NO KEYS FOUND";
    $lines = ["🗝 <b>RECENT KEYS</b>", ""];
    foreach ($rows as $r) $lines[] = "<code>".kvl_bot_h($r['code'] ?? '')."</code> | ".kvl_bot_h($r['plan_label'] ?? '')." | ".kvl_bot_h(strtoupper((string)($r['status'] ?? '')));
    return implode("\n", $lines);
}
function kvl_bot_refs_text(): string
{
    $rows = kvl_db()->query('SELECT code, role, saldo, days, used, max_uses FROM kvl_refs ORDER BY id DESC LIMIT 20')->fetchAll();
    if (!$rows) return "🎁 <b>BOT REFERRALS</b>\n\nAbhi koi referral nahi hai.\n\nAdd: <code>/addref CODE RESELLER 0 30</code>";
    $lines = ["🎁 <b>REFERRALS</b>", ""];
    foreach ($rows as $r) $lines[] = "<code>".kvl_bot_h($r['code'])."</code> — ".kvl_bot_h(strtoupper((string)$r['role']))." | ".kvl_bot_fmt_money($r['saldo'])." | ".(int)$r['days']."d | used ".(int)$r['used']."/".(int)$r['max_uses'];
    $lines[] = ""; $lines[] = "Add: <code>/addref CODE RESELLER 0 30</code>"; $lines[] = "Delete: <code>/delref CODE</code>";
    return implode("\n", $lines);
}
function kvl_bot_users_text(): string
{
    $rows = kvl_db()->query("SELECT username, role, saldo, status FROM kvl_users ORDER BY id DESC LIMIT 20")->fetchAll();
    $lines = ["👥 <b>USERS</b>", ""];
    foreach ($rows as $r) {
        $bal = ($r['role'] === 'owner') ? 'UNLIMITED' : kvl_bot_fmt_money($r['saldo']);
        $st = ((int)$r['status'] === 1) ? 'ACTIVE' : 'BANNED';
        $lines[] = "<b>".kvl_bot_h($r['username'])."</b> | ".kvl_bot_h(strtoupper((string)$r['role']))." | ".$bal." | ".$st;
    }
    $lines[] = ""; $lines[] = "Add: <code>/adduser username pass reseller 0</code>"; $lines[] = "Delete: <code>/deluser username</code>";
    return implode("\n", $lines);
}
function kvl_bot_add_ref(string $text, array $owner): string
{
    $parts = preg_split('/\s+/', trim($text));
    $code = strtoupper(trim($parts[1] ?? ''));
    $role = strtolower(trim($parts[2] ?? 'reseller'));
    $saldo = (int)($parts[3] ?? 0); $days = (int)($parts[4] ?? 30);
    if ($code==='' || !preg_match('/^[A-Z0-9_-]{4,30}$/',$code)) return "USE: /addref CODE RESELLER 0 30";
    if (!in_array($role,['reseller','admin','owner'],true)) $role='reseller';
    $pdo=kvl_db(); $st=$pdo->prepare('SELECT id FROM kvl_refs WHERE code=? LIMIT 1'); $st->execute([$code]);
    if ($st->fetch()) return "❌ REFERRAL CODE ALREADY EXISTS";
    $id=(int)(microtime(true)*1000)+random_int(1,999);
    $pdo->prepare('INSERT INTO kvl_refs (id, code, role, saldo, days, used, max_uses, created_label, created_by, created_at) VALUES (?,?,?,?,?,0,1,?,?,?)')
        ->execute([$id,$code,$role,$saldo,max(1,$days),'Just now',(int)$owner['id'], gmdate('c')]);
    return "✅ REFERRAL ADDED\n\nCODE: <code>".kvl_bot_h($code)."</code>\nROLE: ".kvl_bot_h(strtoupper($role))."\nBALANCE: ".kvl_bot_fmt_money($saldo)."\nDAYS: ".max(1,$days);
}
function kvl_bot_del_ref(string $text): string
{
    $parts=preg_split('/\s+/', trim($text)); $code=strtoupper(trim($parts[1] ?? ''));
    if ($code==='') return "USE: /delref CODE";
    $st=kvl_db()->prepare('DELETE FROM kvl_refs WHERE code=?'); $st->execute([$code]);
    return $st->rowCount() ? "✅ REFERRAL DELETED: <code>".kvl_bot_h($code)."</code>" : "❌ REFERRAL NOT FOUND";
}
function kvl_bot_add_user(string $text, array $owner): string
{
    $parts=preg_split('/\s+/', trim($text));
    $username=strtolower(trim($parts[1] ?? '')); $pass=(string)($parts[2] ?? ''); $role=strtolower(trim($parts[3] ?? 'reseller')); $saldo=(int)($parts[4] ?? 0);
    if ($username==='' || $pass==='') return "USE: /adduser username password reseller 0";
    if (!preg_match('/^[a-z0-9_]{4,25}$/',$username)) return "❌ USERNAME INVALID (4-25 chars, a-z 0-9 _ )";
    if (strlen($pass) < 6) return "❌ PASSWORD MIN 6 CHARS";
    if (!in_array($role,['reseller','admin','owner'],true)) $role='reseller';
    $pdo=kvl_db(); $st=$pdo->prepare('SELECT id FROM kvl_users WHERE username=? LIMIT 1'); $st->execute([$username]);
    if ($st->fetch()) return "❌ USERNAME ALREADY EXISTS";
    $pdo->prepare('INSERT INTO kvl_users (username, fullname, email, password_hash, role, status, saldo, created_at, created_by) VALUES (?,?,?,?,?,1,?,?,?)')
        ->execute([$username,$username,'',password_hash($pass,PASSWORD_DEFAULT),$role,$saldo,gmdate('c'),(int)$owner['id']]);
    return "✅ USER ADDED\n\nUSERNAME: <code>".kvl_bot_h($username)."</code>\nROLE: ".kvl_bot_h(strtoupper($role))."\nBALANCE: ".kvl_bot_fmt_money($saldo);
}
function kvl_bot_del_user(string $text): string
{
    $parts=preg_split('/\s+/', trim($text)); $username=strtolower(trim($parts[1] ?? ''));
    if ($username==='') return "USE: /deluser username";
    if ($username==='kamlesh') return "❌ MAIN OWNER CANNOT BE DELETED";
    $st=kvl_db()->prepare("DELETE FROM kvl_users WHERE username=? AND role <> 'owner'"); $st->execute([$username]);
    return $st->rowCount() ? "✅ USER DELETED: <code>".kvl_bot_h($username)."</code>" : "❌ USER NOT FOUND (owner delete allowed only from panel)";
}

function kvl_bot_state_get(string $chatId): array { $all=kvl_bot_get_json_setting('bot_states',[]); $v=$all[$chatId] ?? []; return is_array($v)?$v:[]; }
function kvl_bot_state_set(string $chatId, ?array $state): void { $all=kvl_bot_get_json_setting('bot_states',[]); if($state===null||$state===[]) unset($all[$chatId]); else $all[$chatId]=$state; kvl_bot_save_json_setting('bot_states',$all); }

function kvl_bot_remember_chat(string $chatId, string $name): void {
    $all=kvl_bot_get_json_setting('bot_chats',[]);
    $all[$chatId] = ['id'=>$chatId,'name'=>$name,'seen'=>gmdate('c')];
    // cap
    if (count($all) > 500) $all = array_slice($all, -500, 500, true);
    kvl_bot_save_json_setting('bot_chats',$all);
}

function kvl_bot_handle_owner_command(string $token, string $chatId, string $text, array $owner, string $fromName=''): bool
{
    $lower = mb_strtolower(trim($text));
    $ownerId = (int)$owner['id'];
    $state = kvl_bot_state_get($chatId);

    // stateful flows
    if (!empty($state['mode'])) {
        $mode = $state['mode'];
        if ($lower === '/cancel' || $lower === 'cancel') { kvl_bot_state_set($chatId,null); kvl_bot_send($token,$chatId,"✅ Cancelled.", ['reply_markup'=>kvl_bot_keyboard(true)]); return true; }
        if ($mode === 'addref') {
            // expect: CODE RESELLER 0 30
            $t = trim($text);
            if (strpos($t,'/') !== 0) $t = '/addref ' . $t;
            $res = kvl_bot_add_ref($t, $owner);
            kvl_bot_state_set($chatId,null);
            kvl_bot_send($token,$chatId,$res, ['reply_markup'=>kvl_bot_keyboard(true)]);
            return true;
        }
        if ($mode === 'delref') {
            $code = strtoupper(trim($text));
            if (strpos($code,'/') !== 0) $code = '/delref ' . $code;
            $res = kvl_bot_del_ref($code);
            kvl_bot_state_set($chatId,null);
            kvl_bot_send($token,$chatId,$res, ['reply_markup'=>kvl_bot_keyboard(true)]);
            return true;
        }
        if ($mode === 'adduser') {
            $t = trim($text);
            if (strpos($t,'/') !== 0) $t = '/adduser ' . $t;
            $res = kvl_bot_add_user($t, $owner);
            kvl_bot_state_set($chatId,null);
            kvl_bot_send($token,$chatId,$res, ['reply_markup'=>kvl_bot_keyboard(true)]);
            return true;
        }
        if ($mode === 'deluser') {
            $u = trim($text);
            if (strpos($u,'/') !== 0) $u = '/deluser ' . $u;
            $res = kvl_bot_del_user($u);
            kvl_bot_state_set($chatId,null);
            kvl_bot_send($token,$chatId,$res, ['reply_markup'=>kvl_bot_keyboard(true)]);
            return true;
        }
        if ($mode === 'broadcast') {
            $msg = trim($text);
            $chats = kvl_bot_get_json_setting('bot_chats', []);
            $sent=0;
            foreach ($chats as $cid=>$info) {
                if ((string)$cid === (string)$chatId) continue;
                kvl_bot_send($token, $cid, "📢 <b>BROADCAST</b>\n\n" . kvl_bot_h($msg));
                $sent++;
            }
            // also save panel announcement
            try {
                $settings = kvl_bot_settings();
                $settings['announcement'] = json_encode(['text'=>$msg,'style'=>'Info','active'=>true], JSON_UNESCAPED_UNICODE);
                // save announcement directly
                $pdo=kvl_db();
                $stmt=$pdo->prepare("INSERT INTO kvl_settings (skey,svalue) VALUES ('announcement',?) ON CONFLICT(skey) DO UPDATE SET svalue=excluded.svalue");
                try { $stmt->execute([$settings['announcement']]); } catch(Throwable $e){ $pdo->prepare('DELETE FROM kvl_settings WHERE skey=?')->execute(['announcement']); $pdo->prepare('INSERT INTO kvl_settings (skey,svalue) VALUES (?,?)')->execute(['announcement',$settings['announcement']]); }
            } catch(Throwable $e) {}
            kvl_bot_state_set($chatId,null);
            kvl_bot_send($token,$chatId,"✅ BROADCAST SENT\n\nUSERS: ".$sent."\nPANEL ANNOUNCEMENT: UPDATED", ['reply_markup'=>kvl_bot_keyboard(true)]);
            return true;
        }
        if ($mode === 'customkey') {
            // format: CODE 1day 1device  OR  CODE 24 1
            $parts = preg_split('/\s+/', trim($text));
            $code = strtoupper(trim($parts[0] ?? ''));
            $rest = implode(' ', array_slice($parts,1));
            $hours = kvl_bot_parse_hours($rest);
            if ($hours===null && isset($parts[1]) && is_numeric($parts[1])) $hours = max(1,(int)$parts[1]);
            $devices = kvl_bot_parse_devices($rest);
            if (isset($parts[2]) && is_numeric($parts[2])) $devices = max(1,(int)$parts[2]);
            if ($code==='' || $hours===null) { kvl_bot_send($token,$chatId,"FORMAT: <code>MYKEY123 1day 1</code>\n( code duration devices )"); return true; }
            $res = kvl_bot_make_key($owner, $hours, $devices, 'BGMI', $code);
            kvl_bot_state_set($chatId,null);
            if (!empty($res['ok'])) kvl_bot_send($token,$chatId,"✅ <b>CUSTOM KEY CREATED</b>\n\nKEY: <code>".kvl_bot_h($res['code'])."</code>\nPLAN: ".kvl_bot_h($res['plan'])."\nDEVICES: ".(int)$res['devices']."\nEXPIRES: ".kvl_bot_h($res['expires'] ?: 'LIFETIME'), ['reply_markup'=>kvl_bot_keyboard(true)]);
            else kvl_bot_send($token,$chatId,"❌ ".kvl_bot_h($res['error'] ?? 'FAILED'), ['reply_markup'=>kvl_bot_keyboard(true)]);
            return true;
        }
        if ($mode === 'setuser') {
            // format: oldusername newusername
            $parts = preg_split('/\s+/', trim($text));
            $old = strtolower(trim($parts[0] ?? ''));
            $new = strtolower(trim($parts[1] ?? ''));
            if ($old==='' || $new==='') { kvl_bot_send($token,$chatId,"FORMAT: <code>oldusername newusername</code>"); return true; }
            if (!preg_match('/^[a-z0-9_]{4,25}$/',$new)) { kvl_bot_send($token,$chatId,"❌ NEW USERNAME INVALID"); return true; }
            $pdo=kvl_db();
            $st=$pdo->prepare('SELECT id FROM kvl_users WHERE username=? LIMIT 1'); $st->execute([$new]); if($st->fetch()){ kvl_bot_send($token,$chatId,"❌ USERNAME ALREADY EXISTS"); return true; }
            $st=$pdo->prepare('UPDATE kvl_users SET username=? WHERE username=?'); $st->execute([$new,$old]);
            kvl_bot_state_set($chatId,null);
            kvl_bot_send($token,$chatId, $st->rowCount() ? "✅ USERNAME UPDATED\n\n".$old." -> ".$new : "❌ USER NOT FOUND", ['reply_markup'=>kvl_bot_keyboard(true)]);
            return true;
        }
    }

    if ($lower === '/start' || $lower === '/help' || $lower === 'help' || $lower === 'menu') {
        kvl_bot_send($token, $chatId, kvl_bot_help_text(true, $fromName ?: (string)($owner['fullname'] ?: 'Owner'), $chatId), ['reply_markup'=>kvl_bot_keyboard(true)]);
        return true;
    }
    if ($lower === '/id' || $lower === 'id') { kvl_bot_send($token,$chatId,"CHAT ID: <code>".kvl_bot_h($chatId)."</code>"); return true; }
    if ($lower === '/prices' || $lower === 'price' || $lower === 'prices') { kvl_bot_send($token,$chatId,kvl_bot_prices_text()); return true; }
    if ($lower === '/balance' || $lower === 'bal' || $lower === 'balance') { kvl_bot_send($token,$chatId,"💰 BALANCE: <b>UNLIMITED</b>"); return true; }
    if ($lower === '/mykeys') { kvl_bot_send($token,$chatId,kvl_bot_recent_keys_text($ownerId)); return true; }
    if ($lower === '/refs' || $lower === 'refs') { kvl_bot_send($token,$chatId,kvl_bot_refs_text(), ['reply_markup'=>['inline_keyboard'=>[[['text'=>'➕ Add Referral','callback_data'=>'refadd'],['text'=>'🗑 Delete Referral','callback_data'=>'refdel']]]]]); return true; }
    if ($lower === '/users' || $lower === 'users') { kvl_bot_send($token,$chatId,kvl_bot_users_text(), ['reply_markup'=>['inline_keyboard'=>[[['text'=>'➕ Add User','callback_data'=>'useradd'],['text'=>'🗑 Delete User','callback_data'=>'userdel']]]]]); return true; }
    if (preg_match('/^\/addref\b/i',$text)) { kvl_bot_send($token,$chatId,kvl_bot_add_ref($text,$owner), ['reply_markup'=>kvl_bot_keyboard(true)]); return true; }
    if (preg_match('/^\/delref\b/i',$text)) { kvl_bot_send($token,$chatId,kvl_bot_del_ref($text), ['reply_markup'=>kvl_bot_keyboard(true)]); return true; }
    if (preg_match('/^\/adduser\b/i',$text)) { kvl_bot_send($token,$chatId,kvl_bot_add_user($text,$owner), ['reply_markup'=>kvl_bot_keyboard(true)]); return true; }
    if (preg_match('/^\/deluser\b/i',$text)) { kvl_bot_send($token,$chatId,kvl_bot_del_user($text), ['reply_markup'=>kvl_bot_keyboard(true)]); return true; }
    if (preg_match('/^\/broadcast\b/i',$text)) {
        $msg = trim(preg_replace('/^\/broadcast\b/i','',$text));
        if ($msg==='') { kvl_bot_state_set($chatId,['mode'=>'broadcast']); kvl_bot_send($token,$chatId,"📢 Broadcast message bhejo.\n(/cancel to stop)"); return true; }
        // reuse state handler logic
        kvl_bot_state_set($chatId,['mode'=>'broadcast']);
        return kvl_bot_handle_owner_command($token,$chatId,$msg,$owner,$fromName);
    }

    if (kvl_bot_is_key_request($text) || preg_match('/\b(\d+)\s*(day|din|hour|hr|h|week|month)\b/u', $lower)) {
        $hours = kvl_bot_parse_hours($text);
        if ($hours === null && preg_match('/^\/(key|gen)\s*$/i', trim($text))) $hours = 24;
        if ($hours === null) {
            if (preg_match('/\b(key|generate|nikal|bana)\b/u', $lower)) { kvl_bot_send($token,$chatId,"FORMAT: <code>/key 1 day 1 device</code>"); return true; }
            return false;
        }
        $devices = kvl_bot_parse_devices($text);
        $res = kvl_bot_make_key($owner, $hours, $devices, 'BGMI');
        if (!empty($res['ok'])) kvl_bot_send($token,$chatId,"✅ <b>KEY GENERATED</b>\n\nKEY: <code>".kvl_bot_h($res['code'])."</code>\nPLAN: ".kvl_bot_h($res['plan'])."\nDEVICES: ".(int)$res['devices']."\nCOST: ".kvl_bot_fmt_money($res['cost'])."\nEXPIRES: ".kvl_bot_h($res['expires'] ?: 'LIFETIME'));
        else kvl_bot_send($token,$chatId,"❌ ".kvl_bot_h($res['error'] ?? 'FAILED'));
        return true;
    }

    return false;
}

function kvl_bot_webhook(): void
{
    $body = kvl_body();
    $botId = trim((string)($_GET['bot_id'] ?? ''));
    $pdo = kvl_db();
    $st = $pdo->prepare("SELECT svalue FROM kvl_settings WHERE skey='bots' LIMIT 1"); $st->execute();
    $bots = json_decode((string)($st->fetchColumn() ?: '[]'), true); if (!is_array($bots)) $bots=[];
    $bot=null; foreach($bots as $b){ if(is_array($b) && $botId!=='' && (string)($b['id']??'')===$botId){$bot=$b;break;} }
    if($bot===null){ foreach($bots as $b){ if(is_array($b) && ($b['status']??'active')==='active'){ $bot=$b; break; } } }
    if(!is_array($bot) || ($bot['status'] ?? 'active') !== 'active') { kvl_json(['ok'=>true]); return; }
    $token = trim((string)($bot['token'] ?? '')); $ownerChat = trim((string)($bot['chatId'] ?? ''));
    if($token==='' || $ownerChat==='') { kvl_json(['ok'=>true]); return; }

    // callback
    if (isset($body['callback_query']) && is_array($body['callback_query'])) {
        $cb=$body['callback_query']; $cbId=(string)($cb['id'] ?? ''); $data=(string)($cb['data'] ?? '');
        $from=$cb['from'] ?? []; $msg=$cb['message'] ?? []; $chatId=(string)(($msg['chat'] ?? [])['id'] ?? ($from['id'] ?? ''));
        $fromName=trim(((string)($from['first_name'] ?? '')) . ' ' . ((string)($from['last_name'] ?? '')));
        kvl_bot_answer_cb($token,$cbId);
        $isOwnerChat = ((string)$chatId === (string)$ownerChat);
        $owner = kvl_bot_owner_user();
        kvl_bot_remember_chat((string)$chatId, $fromName);

        if ($isOwnerChat && $owner) {
            if ($data==='refadd') { kvl_bot_state_set((string)$chatId,['mode'=>'addref']); kvl_bot_send($token,$chatId,"🎁 Referral add format bhejo:\n<code>CODE ROLE SALDO DAYS</code>\nExample: <code>VIP10 reseller 0 30</code>\n(/cancel)"); kvl_json(['ok'=>true]); return; }
            if ($data==='refdel') { kvl_bot_state_set((string)$chatId,['mode'=>'delref']); kvl_bot_send($token,$chatId,"🗑 Delete referral code bhejo:\n<code>VIP10</code>\n(/cancel)"); kvl_json(['ok'=>true]); return; }
            if ($data==='useradd') { kvl_bot_state_set((string)$chatId,['mode'=>'adduser']); kvl_bot_send($token,$chatId,"👤 New user format bhejo:\n<code>username password role saldo</code>\nExample: <code>demo123 pass123 reseller 0</code>\n(/cancel)"); kvl_json(['ok'=>true]); return; }
            if ($data==='userdel') { kvl_bot_state_set((string)$chatId,['mode'=>'deluser']); kvl_bot_send($token,$chatId,"🗑 Delete username bhejo:\n<code>username</code>\n(/cancel)"); kvl_json(['ok'=>true]); return; }
            if ($data==='broadcast') { kvl_bot_state_set((string)$chatId,['mode'=>'broadcast']); kvl_bot_send($token,$chatId,"📢 Broadcast message bhejo.\n(/cancel)"); kvl_json(['ok'=>true]); return; }
            if ($data==='customkey') { kvl_bot_state_set((string)$chatId,['mode'=>'customkey']); kvl_bot_send($token,$chatId,"✏️ Custom key format bhejo:\n<code>MYKEY123 1day 1</code>\n(code duration devices)\n(/cancel)"); kvl_json(['ok'=>true]); return; }
            if ($data==='setuser') { kvl_bot_state_set((string)$chatId,['mode'=>'setuser']); kvl_bot_send($token,$chatId,"✏️ Username change format bhejo:\n<code>oldusername newusername</code>\n(/cancel)"); kvl_json(['ok'=>true]); return; }
            $map = ['key'=>'/key 1 day 1 device','mykeys'=>'/mykeys','balance'=>'/balance','prices'=>'/prices','owner'=>'owner','id'=>'/id','ref'=>'/refs','users'=>'/users','help'=>'/help'];
            $cmd = $map[$data] ?? '/help';
            if ($cmd==='owner') { kvl_bot_send($token,$chatId,"👑 <b>OWNER</b>\n@KAMLESHMODZZ"); kvl_json(['ok'=>true]); return; }
            if ($cmd==='/key 1 day 1 device') { kvl_bot_send($token,$chatId,"Key format bhejo:\n<code>1 din 1 device key</code>\nYa <code>/key 24h 1</code>"); kvl_json(['ok'=>true]); return; }
            kvl_bot_handle_owner_command($token,$chatId,$cmd,$owner,$fromName);
            kvl_json(['ok'=>true]); return;
        }

        // normal user callbacks
        $map = ['prices'=>'/prices','id'=>'/id','owner'=>'owner','help'=>'/help','balance'=>'/balance','mykeys'=>'/mykeys','key'=>'/key','customkey'=>'customkey','setuser'=>'setuser','ref'=>'ref','users'=>'users','broadcast'=>'broadcast'];
        $cmd = $map[$data] ?? '/help';
        if ($cmd==='owner') kvl_bot_send($token,$chatId,"👑 <b>OWNER</b>\n@KAMLESHMODZZ");
        elseif ($cmd==='/prices') kvl_bot_send($token,$chatId,kvl_bot_prices_text());
        elseif ($cmd==='/id') kvl_bot_send($token,$chatId,"CHAT ID: <code>".kvl_bot_h($chatId)."</code>");
        elseif ($cmd==='/balance') kvl_bot_send($token,$chatId,"BALANCE: CONTACT OWNER\n@KAMLESHMODZZ");
        elseif ($cmd==='/key') kvl_bot_send($token,$chatId,"❌ KEY GENERATE SIRF OWNER KAR SAKTA HAI.\nCONTACT: @KAMLESHMODZZ");
        elseif ($cmd==='customkey') kvl_bot_send($token,$chatId,"❌ CUSTOM KEY SIRF OWNER KAR SAKTA HAI.");
        elseif ($cmd==='setuser') kvl_bot_send($token,$chatId,"Username change panel owner se contact karo.");
        elseif ($cmd==='ref' || $cmd==='users' || $cmd==='broadcast') kvl_bot_send($token,$chatId,"❌ OWNER ACCESS ONLY.");
        elseif ($cmd==='/mykeys') kvl_bot_send($token,$chatId,"❌ SIRF OWNER.");
        else kvl_bot_send($token,$chatId,kvl_bot_help_text(false,$fromName,$chatId),['reply_markup'=>kvl_bot_keyboard(false)]);
        kvl_json(['ok'=>true]); return;
    }

    $msg = $body['message'] ?? null;
    if (!is_array($msg)) { kvl_json(['ok'=>true]); return; }
    $text = trim((string)($msg['text'] ?? $msg['caption'] ?? ''));
    $from = $msg['from'] ?? []; $fromId=(string)($from['id'] ?? '');
    $fromName=trim(((string)($from['first_name'] ?? '')) . ' ' . ((string)($from['last_name'] ?? '')));
    $username=(string)($from['username'] ?? '');
    $chat=$msg['chat'] ?? []; $chatId=(string)($chat['id'] ?? $fromId); $chatType=(string)($chat['type'] ?? 'private');
    if ($chatType !== 'private' || $text==='') { kvl_json(['ok'=>true]); return; }

    kvl_bot_remember_chat((string)$chatId, $fromName);
    $isOwnerChat = ((string)$chatId === (string)$ownerChat);
    $lower = mb_strtolower(trim($text));

    // forward normal user messages to owner
    if (!$isOwnerChat) {
        $ownerText = "📩 <b>NEW BOT MESSAGE</b>\n\nFROM: " . kvl_bot_h($fromName ?: 'User') . ($username ? " (@".kvl_bot_h($username).")" : "") . "\nID: <code>".kvl_bot_h($fromId)."</code>\nBOT: ".kvl_bot_h((string)($bot['name'] ?? ''))."\n\nMESSAGE:\n".kvl_bot_h(mb_substr($text,0,1000));
        kvl_bot_send($token,$ownerChat,$ownerText);
    }

    $owner = kvl_bot_owner_user();
    if ($isOwnerChat && $owner) {
        $handled = kvl_bot_handle_owner_command($token,$chatId,$text,$owner,$fromName);
        if (!$handled) kvl_bot_send($token,$chatId,"❓ SAMJH NAHI AAYA\n\n".kvl_bot_help_text(true,$fromName ?: (string)($owner['fullname']?:'Owner'),$chatId), ['reply_markup'=>kvl_bot_keyboard(true)]);
        kvl_json(['ok'=>true]); return;
    }

    // normal user
    if ($lower==='/start' || $lower==='/help' || $lower==='menu' || $lower==='help') {
        kvl_bot_send($token,$chatId,kvl_bot_help_text(false,$fromName,$chatId), ['reply_markup'=>kvl_bot_keyboard(false)]);
        kvl_json(['ok'=>true]); return;
    }
    if ($lower==='/id') { kvl_bot_send($token,$chatId,"CHAT ID: <code>".kvl_bot_h($chatId)."</code>"); kvl_json(['ok'=>true]); return; }
    if ($lower==='/prices' || $lower==='price' || $lower==='prices') { kvl_bot_send($token,$chatId,kvl_bot_prices_text()); kvl_json(['ok'=>true]); return; }
    if (kvl_bot_is_key_request($text)) { kvl_bot_send($token,$chatId,"❌ KEY GENERATE SIRF OWNER KAR SAKTA HAI.\nCONTACT: @KAMLESHMODZZ"); kvl_json(['ok'=>true]); return; }
    kvl_bot_send($token,$chatId,"✅ MESSAGE RECEIVED. OWNER WILL REPLY SOON.");
    kvl_json(['ok'=>true]);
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
