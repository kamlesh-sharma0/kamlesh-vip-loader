<?php
// CREATE BY @KAMLESHMODZZ CHANNEL LINK @SRCWALA1
declare(strict_types=1);

/**
 * KAMLESH VIP PANEL — backend core.
 * Plain PHP + PDO. SQLite locally, PostgreSQL (Neon) in production.
 */

const KVL_SCHEMA_VERSION = '1';
const KVL_DEFAULT_APPEARANCE = '{"logo":"K","accent":"#0b63e5","size":"normal","font":"inter"}';
const KVL_DEFAULT_ANNOUNCEMENT = '{"text":"⚡ New PUBG keys live — instant delivery, 24×7 support.","style":"Info","active":true}';

function kvl_now(?int $ts = null): string
{
    return date('Y-m-d H:i:s', $ts ?? time());
}

function kvl_driver(): string
{
    return $GLOBALS['kvl_driver'] ?? 'sqlite';
}

function kvl_env(string $key, string $default = ''): string
{
    $v = getenv($key);
    if ($v !== false && $v !== '') return (string)$v;
    if (isset($_SERVER[$key]) && (string)$_SERVER[$key] !== '') return (string)$_SERVER[$key];
    return $default;
}

function kvl_load_local_config(): void
{
    static $loaded = false;
    if ($loaded) return;
    $loaded = true;
    $file = dirname(__DIR__) . '/config.php';
    if (is_file($file)) {
        $cfg = require $file;
        if (is_array($cfg)) {
            foreach ($cfg as $k => $v) {
                if (is_string($k) && (is_string($v) || is_numeric($v) || is_bool($v))) {
                    if (getenv($k) === false || getenv($k) === '') {
                        putenv($k . '=' . (is_bool($v) ? ($v ? '1' : '0') : (string)$v));
                        $_ENV[$k] = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
                    }
                }
            }
        }
    }
}

function kvl_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    kvl_load_local_config();

    $mysqlHost = (string) kvl_env('DB_HOST', '');
    $mysqlDb = (string) kvl_env('DB_NAME', '');
    $url = (string) kvl_env('DATABASE_URL', '');
    $driver = strtolower((string) kvl_env('DB_DRIVER', ''));

    if ($mysqlHost !== '' && $mysqlDb !== '') {
        $driver = 'mysql';
    } elseif ($driver === '') {
        if (str_starts_with($url, 'mysql://')) $driver = 'mysql';
        elseif ($url !== '') $driver = 'pgsql';
        else $driver = 'sqlite';
    }

    if ($driver === 'mysql') {
        if ($mysqlHost !== '' && $mysqlDb !== '') {
            $host = $mysqlHost;
            $port = (string) kvl_env('DB_PORT', '3306');
            $db = $mysqlDb;
            $user = (string) kvl_env('DB_USER', '');
            $pass = (string) kvl_env('DB_PASS', '');
        } else {
            $parts = parse_url($url);
            if ($parts === false || empty($parts['host'])) {
                throw new RuntimeException('Invalid DATABASE_URL');
            }
            $host = (string)$parts['host'];
            $port = (string)($parts['port'] ?? 3306);
            $db = ltrim((string)($parts['path'] ?? '/'), '/');
            $user = urldecode((string)($parts['user'] ?? ''));
            $pass = urldecode((string)($parts['pass'] ?? ''));
        }
        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $db . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
            PDO::ATTR_TIMEOUT            => 15,
        ]);
        $GLOBALS['kvl_driver'] = 'mysql';
    } elseif ($driver === 'pgsql' || $url !== '') {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            throw new RuntimeException('Invalid DATABASE_URL');
        }
        parse_str($parts['query'] ?? '', $query);
        $sslmode = $query['sslmode'] ?? 'require';
        $dsn = 'pgsql:host=' . $parts['host']
            . ';port=' . ($parts['port'] ?? 5432)
            . ';dbname=' . ltrim($parts['path'] ?? '/postgres', '/')
            . ';sslmode=' . $sslmode;
        $pdo = new PDO($dsn, urldecode((string)($parts['user'] ?? '')), urldecode((string)($parts['pass'] ?? '')), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
            PDO::ATTR_TIMEOUT            => 15,
        ]);
        $GLOBALS['kvl_driver'] = 'pgsql';
    } else {
        $file = (string) (kvl_env('SQLITE_PATH', dirname(__DIR__) . '/writable/app.sqlite'));
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA busy_timeout=5000');
        $pdo->exec('PRAGMA foreign_keys=ON');
        $GLOBALS['kvl_driver'] = 'sqlite';
    }

    kvl_migrate($pdo);
    kvl_seed($pdo);
    return $pdo;
}

function kvl_ensure_column(PDO $pdo, string $table, string $column, string $ddl): void
{
    try {
        if (kvl_driver() === 'sqlite') {
            $cols = $pdo->query("PRAGMA table_info(" . $table . ")")->fetchAll();
            foreach ($cols as $c) { if ((string)($c['name'] ?? '') === $column) return; }
        }
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$ddl}");
    } catch (Throwable $e) { /* ignore */ }
}

function kvl_migrate(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS kvl_meta (k TEXT PRIMARY KEY, v TEXT)');

    $st = $pdo->prepare('SELECT v FROM kvl_meta WHERE k = ?');
    $st->execute(['schema_version']);
    $current = (string) ($st->fetchColumn() ?: '');
    if ($current !== KVL_SCHEMA_VERSION) {
        $file = __DIR__ . '/schema_' . kvl_driver() . '.sql';
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException('Schema file missing: ' . $file);
        }
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $pdo->exec($statement);
        }
        $up = kvl_driver()==='mysql'
            ? $pdo->prepare('INSERT INTO kvl_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')
            : $pdo->prepare('INSERT INTO kvl_meta (k, v) VALUES (?, ?) ON CONFLICT (k) DO UPDATE SET v = excluded.v');
        $up->execute(['schema_version', KVL_SCHEMA_VERSION]);
    }
    kvl_ensure_column($pdo, 'kvl_users', 'created_by', kvl_driver()==='mysql' ? 'created_by BIGINT NULL' : (kvl_driver()==='sqlite' ? 'created_by INTEGER' : 'created_by BIGINT'));
}

function kvl_seed(PDO $pdo): void
{
    $count = (int) $pdo->query('SELECT COUNT(*) FROM kvl_users')->fetchColumn();
    if ($count === 0) {
        $username = strtolower(trim((string) (kvl_env('OWNER_USERNAME', 'kamlesh'))));
        $password = (string) kvl_env('OWNER_PASSWORD', 'kamlesh@123');
        $fullname = trim((string) kvl_env('OWNER_NAME', 'Kamlesh')) ?: 'Kamlesh';
        $st = $pdo->prepare(
            'INSERT INTO kvl_users (username, fullname, email, password_hash, role, status, saldo, created_at)
             VALUES (?, ?, ?, ?, ?, 1, 0, ?)'
        );
        $st->execute([$username, $fullname, '', password_hash($password, PASSWORD_DEFAULT), 'owner', kvl_now()]);
    }

    $defaults = [
        'brand'        => 'KAMLESH',
        'tagline'      => 'VIP PANEL',
        'contact'      => '@KAMLESHMODZZ',
        'mod'          => 'KAMLESH LOADER',
        'floatText'    => 'KAMLESH VIP • SAFE • FAST',
        'currency'     => 'USD',
        'saldo'        => '0',
        'maint'        => '0',
        'floatOn'      => '1',
        'safe'         => '1',
        'bannerHidden' => '0',
        'announcement' => KVL_DEFAULT_ANNOUNCEMENT,
        'appearance'   => KVL_DEFAULT_APPEARANCE,
    ];
    $ins = kvl_driver()==='mysql'
        ? $pdo->prepare('INSERT IGNORE INTO kvl_settings (skey, svalue) VALUES (?, ?)')
        : $pdo->prepare('INSERT INTO kvl_settings (skey, svalue) VALUES (?, ?) ON CONFLICT (skey) DO NOTHING');
    foreach ($defaults as $key => $value) {
        $ins->execute([$key, $value]);
    }

    $plans = (int) $pdo->query('SELECT COUNT(*) FROM kvl_plans')->fetchColumn();
    if ($plans === 0) {
        $seed = [
            [1, 2,    '2 Hours',  '',       80],
            [2, 5,    '5 Hours',  '',       150],
            [3, 12,   '12 Hours', '',       250],
            [4, 24,   '1 Day',    'Popular', 350],
            [5, 72,   '3 Days',   '',       500],
            [6, 168,  '1 Week',   'Best',   800],
            [7, 720,  '1 Month',  '',       1500],
            [8, 2160, '3 Months', '',       3200],
            [9, 0,    'Lifetime', 'Lifetime', 6000],
        ];
        $st = $pdo->prepare('INSERT INTO kvl_plans (id, hours, label, tag, per, sort_order) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($seed as $i => $row) {
            $st->execute([$row[0], $row[1], $row[2], $row[3], $row[4], $i]);
        }
    }
}

/* ------------------------------ HTTP helpers ------------------------------ */

function kvl_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function kvl_fail(string $message, int $status = 400): void
{
    kvl_json(['error' => $message], $status);
}

function kvl_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    if (strlen($raw) > 2 * 1024 * 1024) {
        kvl_fail('Request too large', 413);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        kvl_fail('Invalid JSON body', 400);
    }
    return $data;
}

function kvl_client_ip(): string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
        $value = $_SERVER[$key] ?? '';
        if ($value === '') {
            continue;
        }
        $first = trim(explode(',', $value)[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }
    return '0.0.0.0';
}

/* ------------------------------ sanitising ------------------------------ */

function kvl_str($value, int $max = 200): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $value = trim((string) $value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';
    return mb_substr($value, 0, $max);
}

function kvl_int($value, int $default = 0, ?int $min = null, ?int $max = null): int
{
    if (!is_numeric($value)) {
        return $default;
    }
    $n = (int) $value;
    if ($min !== null && $n < $min) {
        $n = $min;
    }
    if ($max !== null && $n > $max) {
        $n = $max;
    }
    return $n;
}

function kvl_bool($value): string
{
    return !empty($value) ? '1' : '0';
}

function kvl_role(string $role): string
{
    $role = strtolower(trim($role));
    return in_array($role, ['owner', 'admin', 'reseller'], true) ? $role : 'reseller';
}

function kvl_role_label(string $role): string
{
    return ['owner' => 'Owner', 'admin' => 'Admin', 'reseller' => 'Reseller'][$role] ?? 'Reseller';
}

/* ------------------------------ settings ------------------------------ */

function kvl_setting(string $key, string $default = ''): string
{
    $st = kvl_db()->prepare('SELECT svalue FROM kvl_settings WHERE skey = ?');
    $st->execute([$key]);
    $value = $st->fetchColumn();
    return $value === false || $value === null ? $default : (string) $value;
}

function kvl_set_setting(string $key, string $value): void
{
    $st = kvl_db()->prepare(
        kvl_driver()==='mysql'
            ? 'INSERT INTO kvl_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)'
            : 'INSERT INTO kvl_settings (skey, svalue) VALUES (?, ?) ON CONFLICT (skey) DO UPDATE SET svalue = excluded.svalue'
    );
    $st->execute([$key, $value]);
}

/* ------------------------------ auth ------------------------------ */

function kvl_issue_token(int $userId): string
{
    $raw = bin2hex(random_bytes(32));
    $st = kvl_db()->prepare('INSERT INTO kvl_tokens (token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)');
    $st->execute([hash('sha256', $raw), $userId, kvl_now(), kvl_now(time() + 60 * 60 * 24 * 30)]);
    return $raw;
}

function kvl_bearer(): ?string
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($header === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $header = (string) $value;
                break;
            }
        }
    }
    if (preg_match('/^\s*Bearer\s+(.+?)\s*$/i', $header, $m)) {
        return $m[1];
    }
    return null;
}

function kvl_current_user(): ?array
{
    $token = kvl_bearer();
    if ($token === null || $token === '') {
        return null;
    }
    $st = kvl_db()->prepare(
        'SELECT u.* FROM kvl_tokens t JOIN kvl_users u ON u.id = t.user_id
         WHERE t.token_hash = ? AND t.expires_at > ? AND u.status = 1 LIMIT 1'
    );
    $st->execute([hash('sha256', $token), kvl_now()]);
    $user = $st->fetch();
    return $user ?: null;
}

function kvl_require_auth(?string $role = null): array
{
    $user = kvl_current_user();
    if ($user === null) {
        kvl_fail('Login required', 401);
    }
    if ($role !== null) {
        $allowed = is_array($role) ? $role : [$role];
        if (!in_array((string) $user['role'], $allowed, true)) {
            kvl_fail('Access denied', 403);
        }
    }
    return $user;
}

function kvl_public_user(array $user): array
{
    $role = (string) $user['role'];
    $isOwner = $role === 'owner';
    $isAdmin = $role === 'admin';
    return [
        'id'       => (int) $user['id'],
        'username' => (string) $user['username'],
        'fullname' => (string) $user['fullname'],
        'email'    => (string) ($user['email'] ?? ''),
        'role'     => $role,
        'status'   => (int) $user['status'],
        'saldo'    => $isOwner ? 'Unlimited' : (int) $user['saldo'],
        'perms'    => [
            'owner_panel' => $isOwner,
            'manage_users' => $isOwner || $isAdmin,
            'create_referral' => $isOwner || $isAdmin,
            'see_referrals' => $isOwner || $isAdmin,
            'settings_studio' => $isOwner,
            'bot_board' => $isOwner,
        ],
    ];
}

/* ------------------------------ login throttle ------------------------------ */

function kvl_login_blocked(string $username, string $ip): bool
{
    $st = kvl_db()->prepare('SELECT COUNT(*) FROM kvl_attempts WHERE username = ? AND ip = ? AND attempted_at > ?');
    $st->execute([$username, $ip, kvl_now(time() - 600)]);
    return (int) $st->fetchColumn() >= 8;
}

function kvl_login_failed(string $username, string $ip): void
{
    $st = kvl_db()->prepare('INSERT INTO kvl_attempts (username, ip, attempted_at) VALUES (?, ?, ?)');
    $st->execute([$username, $ip, kvl_now()]);
    if (random_int(1, 25) === 1) {
        kvl_db()->prepare('DELETE FROM kvl_attempts WHERE attempted_at < ?')->execute([kvl_now(time() - 86400)]);
    }
}

function kvl_login_ok(string $username, string $ip): void
{
    $st = kvl_db()->prepare('DELETE FROM kvl_attempts WHERE username = ? AND ip = ?');
    $st->execute([$username, $ip]);
}

/* ------------------------------ state ------------------------------ */

function kvl_key_label(?string $createdAt, string $stored): string
{
    if ($stored !== '') {
        return $stored;
    }
    if (!$createdAt) {
        return '';
    }
    $ts = strtotime($createdAt) ?: time();
    $day = date('Y-m-d', $ts);
    if ($day === date('Y-m-d')) {
        return 'Today, ' . date('H:i', $ts);
    }
    if ($day === date('Y-m-d', time() - 86400)) {
        return 'Yesterday';
    }
    return date('d M Y', $ts);
}

function kvl_state(array $user): array
{
    $pdo = kvl_db();
    $settings = [];
    foreach ($pdo->query('SELECT skey, svalue FROM kvl_settings') as $row) {
        $settings[$row['skey']] = $row['svalue'];
    }

    $plans = [];
    foreach ($pdo->query('SELECT id, hours, label, tag, per FROM kvl_plans ORDER BY sort_order, id') as $row) {
        $plans[] = [
            'id'    => (int) $row['id'],
            'hours' => (int) $row['hours'],
            'label' => (string) $row['label'],
            'tag'   => (string) $row['tag'],
            'per'   => (int) $row['per'],
        ];
    }

    $isOwner = $user['role'] === 'owner';
    $isAdmin = $user['role'] === 'admin';
    $isStaff = in_array($user['role'], ['owner', 'admin'], true);

    if ($isStaff) {
        $rows = $pdo->query('SELECT * FROM kvl_keys ORDER BY id DESC')->fetchAll();
    } else {
        $st = $pdo->prepare('SELECT * FROM kvl_keys WHERE owner_id = ? ORDER BY id DESC');
        $st->execute([(int) $user['id']]);
        $rows = $st->fetchAll();
    }
    $keys = [];
    foreach ($rows as $row) {
        $keys[] = [
            'id'        => (int) $row['id'],
            'code'      => (string) $row['code'],
            'game'      => (string) $row['game'],
            'planLabel' => (string) $row['plan_label'],
            'devices'   => (int) $row['devices'],
            'max'       => (int) $row['max_devices'],
            'status'    => (string) $row['status'],
            'created'   => kvl_key_label($row['created_at'], (string) $row['created_label']),
        ];
    }

    $userRows = [];
    if ($isOwner) {
        $userRows = $pdo->query(
            'SELECT u.id, u.username, u.role, u.status, u.saldo,
                    (SELECT COUNT(*) FROM kvl_keys k WHERE k.owner_id = u.id) AS key_count
             FROM kvl_users u ORDER BY u.id'
        )->fetchAll();
    } elseif ($isAdmin) {
        $st = $pdo->prepare(
            'SELECT u.id, u.username, u.role, u.status, u.saldo,
                    (SELECT COUNT(*) FROM kvl_keys k WHERE k.owner_id = u.id) AS key_count
             FROM kvl_users u WHERE u.id = ? OR u.created_by = ? ORDER BY u.id'
        );
        $st->execute([(int) $user['id'], (int) $user['id']]);
        $userRows = $st->fetchAll();
    } else {
        $st = $pdo->prepare(
            'SELECT u.id, u.username, u.role, u.status, u.saldo,
                    (SELECT COUNT(*) FROM kvl_keys k WHERE k.owner_id = u.id) AS key_count
             FROM kvl_users u WHERE u.id = ?'
        );
        $st->execute([(int) $user['id']]);
        $userRows = $st->fetchAll();
    }
    $users = [];
    foreach ($userRows as $row) {
        $role = (string) $row['role'];
        $users[] = [
            'id'     => (int) $row['id'],
            'name'   => (string) $row['username'],
            'role'   => kvl_role_label($role),
            'keys'   => (int) $row['key_count'],
            'saldo'  => $role === 'owner' ? 'Unlimited' : (int) $row['saldo'],
            'status' => ((int) $row['status']) === 1 ? 'Active' : 'Banned',
        ];
    }

    $refs = [];
    if ($isOwner) {
        $refRows = $pdo->query('SELECT * FROM kvl_refs ORDER BY id DESC')->fetchAll();
    } elseif ($isAdmin) {
        $st = $pdo->prepare('SELECT * FROM kvl_refs WHERE created_by = ? ORDER BY id DESC');
        $st->execute([(int) $user['id']]);
        $refRows = $st->fetchAll();
    } else {
        $refRows = [];
    }
    foreach ($refRows as $row) {
        $refs[] = [
            'id'      => (int) $row['id'],
            'code'    => (string) $row['code'],
            'level'   => kvl_role_label((string) $row['role']),
            'saldo'   => (int) $row['saldo'],
            'days'    => (int) $row['days'],
            'used'    => (int) $row['used'],
            'created' => kvl_key_label($row['created_at'], (string) $row['created_label']),
        ];
    }

    $appearance = json_decode($settings['appearance'] ?? KVL_DEFAULT_APPEARANCE, true);
    $announcement = json_decode($settings['announcement'] ?? KVL_DEFAULT_ANNOUNCEMENT, true);
    $bots = json_decode($settings['bots'] ?? '[]', true);

    $wallet = $isOwner ? 'Unlimited' : (int) $user['saldo'];

    return [
        'userName'     => $user['fullname'] !== '' ? (string) $user['fullname'] : ucfirst((string) $user['username']),
        'brand'        => $settings['brand'] ?? 'KAMLESH',
        'tagline'      => $settings['tagline'] ?? 'VIP PANEL',
        'contact'      => $settings['contact'] ?? '',
        'mod'          => $settings['mod'] ?? 'KAMLESH LOADER',
        'floatText'    => $settings['floatText'] ?? '',
        'saldo'        => $wallet,
        'currency'     => $settings['currency'] ?? 'USD',
        'announcement' => is_array($announcement) ? $announcement : json_decode(KVL_DEFAULT_ANNOUNCEMENT, true),
        'maint'        => ($settings['maint'] ?? '0') === '1',
        'floatOn'      => ($settings['floatOn'] ?? '1') === '1',
        'safe'         => ($settings['safe'] ?? '1') === '1',
        'bannerHidden' => ($settings['bannerHidden'] ?? '0') === '1',
        'appearance'   => is_array($appearance) ? $appearance : json_decode(KVL_DEFAULT_APPEARANCE, true),
        'plans'        => $plans,
        'keys'         => $keys,
        'users'        => $users,
        'refs'         => $refs,
        'bots'         => $isOwner && is_array($bots) ? array_values($bots) : [],
    ];
}

function kvl_save_state(array $user, array $state): void
{
    $pdo = kvl_db();
    $isOwner = $user['role'] === 'owner';

    $pdo->beginTransaction();
    try {
        if ($isOwner) {
            kvl_save_settings($state);
            if (isset($state['plans']) && is_array($state['plans'])) {
                kvl_save_plans($state['plans']);
            }
        }
        if (($isOwner || (($user['role'] ?? '') === 'admin')) && isset($state['refs']) && is_array($state['refs'])) {
            kvl_save_refs($state['refs'], $user);
        }
        if (isset($state['keys']) && is_array($state['keys'])) {
            kvl_save_keys($state['keys'], $user, $isOwner);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function kvl_save_settings(array $state): void
{
    $strings = ['brand', 'tagline', 'contact', 'mod', 'floatText', 'currency'];
    foreach ($strings as $key) {
        if (array_key_exists($key, $state)) {
            kvl_set_setting($key, kvl_str($state[$key], $key === 'contact' ? 80 : 60));
        }
    }
    foreach (['maint', 'floatOn', 'safe'] as $key) {
        if (array_key_exists($key, $state)) {
            kvl_set_setting($key, kvl_bool($state[$key]));
        }
    }
    if (isset($state['announcement']) && is_array($state['announcement'])) {
        $a = [
            'text'   => kvl_str($state['announcement']['text'] ?? '', 180),
            'style'  => kvl_str($state['announcement']['style'] ?? 'Info', 20),
            'active' => !empty($state['announcement']['active']),
        ];
        kvl_set_setting('announcement', json_encode($a, JSON_UNESCAPED_UNICODE));
    }
    if (isset($state['appearance']) && is_array($state['appearance'])) {
        $ap = [
            'logo'   => kvl_str($state['appearance']['logo'] ?? 'K', 4) ?: 'K',
            'accent' => kvl_str($state['appearance']['accent'] ?? '#0b63e5', 9),
            'size'   => kvl_str($state['appearance']['size'] ?? 'normal', 12),
            'font'   => kvl_str($state['appearance']['font'] ?? 'serif', 12),
        ];
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $ap['accent'])) {
            $ap['accent'] = '#0b63e5';
        }
        if (!in_array($ap['size'], ['compact', 'normal', 'large', 'xl'], true)) {
            $ap['size'] = 'normal';
        }
        if (!in_array($ap['font'], ['inter', 'system', 'rounded', 'serif'], true)) {
            $ap['font'] = 'serif';
        }
        kvl_set_setting('appearance', json_encode($ap, JSON_UNESCAPED_UNICODE));
    }
    if (isset($state['bots']) && is_array($state['bots'])) {
        $bots = [];
        foreach ($state['bots'] as $b) {
            if (!is_array($b)) continue;
            $bots[] = [
                'id' => kvl_int($b['id'] ?? 0, 0, 0, PHP_INT_MAX),
                'name' => kvl_str($b['name'] ?? 'Bot', 60),
                'username' => kvl_str($b['username'] ?? '', 60),
                'token' => kvl_str($b['token'] ?? '', 120),
                'chatId' => kvl_str($b['chatId'] ?? '', 40),
                'note' => kvl_str($b['note'] ?? '', 120),
                'status' => kvl_str($b['status'] ?? 'active', 20),
                'created' => kvl_str($b['created'] ?? 'Just now', 40),
            ];
            if (count($bots) >= 20) break;
        }
        kvl_set_setting('bots', json_encode($bots, JSON_UNESCAPED_UNICODE));
    }
}

function kvl_save_plans(array $plans): void
{
    $pdo = kvl_db();
    $pdo->exec('DELETE FROM kvl_plans');
    $st = $pdo->prepare('INSERT INTO kvl_plans (id, hours, label, tag, per, sort_order) VALUES (?, ?, ?, ?, ?, ?)');
    $seen = [];
    $order = 0;
    foreach ($plans as $plan) {
        if (!is_array($plan)) {
            continue;
        }
        $id = kvl_int($plan['id'] ?? 0, 0, 1);
        if ($id === 0) {
            $id = (int) round(microtime(true) * 1000) + $order;
        }
        if (isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $st->execute([
            $id,
            kvl_int($plan['hours'] ?? 0, 0, 0, 100000),
            kvl_str($plan['label'] ?? 'Plan', 60) ?: 'Plan',
            kvl_str($plan['tag'] ?? '', 20),
            kvl_int($plan['per'] ?? 0, 0, 0, PHP_INT_MAX),
            $order++,
        ]);
    }
}

function kvl_save_refs(array $refs, array $user): void
{
    $pdo = kvl_db();
    $isOwner = ($user['role'] ?? '') === 'owner';
    $isAdmin = ($user['role'] ?? '') === 'admin';
    if (!$isOwner && !$isAdmin) return;

    $existing = [];
    foreach ($pdo->query('SELECT * FROM kvl_refs') as $row) {
        $existing[(int)$row['id']] = $row;
    }

    $keep = [];
    foreach ($refs as $ref) {
        if (!is_array($ref)) continue;
        $id = kvl_int($ref['id'] ?? 0, 0, 1);
        $code = strtoupper(kvl_str($ref['code'] ?? '', 30));
        if ($code === '' || !preg_match('/^[A-Z0-9_-]{4,30}$/', $code)) continue;

        $level = strtolower(kvl_str($ref['level'] ?? 'reseller', 20));
        // admins can only create reseller refs
        if ($isAdmin) $level = 'reseller';
        if (!in_array($level, ['owner','admin','reseller'], true)) $level = 'reseller';
        // only owner can create owner/admin referral
        if (!$isOwner && in_array($level, ['owner','admin'], true)) $level = 'reseller';

        if ($id > 0 && isset($existing[$id])) {
            $row = $existing[$id];
            // only owner or creator can keep/edit
            if (!$isOwner && (int)$row['created_by'] !== (int)$user['id']) continue;
            $keep[$id] = true;
            $pdo->prepare('UPDATE kvl_refs SET code=?, role=?, saldo=?, days=?, created_label=? WHERE id=?')
                ->execute([
                    $code,
                    $level,
                    kvl_int($ref['saldo'] ?? $row['saldo'], 0, 0, PHP_INT_MAX),
                    kvl_int($ref['days'] ?? $row['days'], 30, 1, 3650),
                    kvl_str($ref['created'] ?? $row['created_label'], 40),
                    $id
                ]);
        } else {
            // create new
            $id = $id > 0 ? $id : (int) round(microtime(true) * 1000) + random_int(1,999);
            if (isset($existing[$id])) $id = (int) round(microtime(true) * 1000) + random_int(1000,9999);
            $pdo->prepare('INSERT INTO kvl_refs (id, code, role, saldo, days, used, max_uses, created_label, created_by, created_at) VALUES (?,?,?,?,?,0,1,?,?,?)')
                ->execute([
                    $id, $code, $level,
                    kvl_int($ref['saldo'] ?? 0, 0, 0, PHP_INT_MAX),
                    kvl_int($ref['days'] ?? 30, 30, 1, 3650),
                    kvl_str($ref['created'] ?? 'Just now', 40),
                    (int)$user['id'],
                    kvl_now(),
                ]);
            $keep[$id] = true;
            $existing[$id] = ['id'=>$id,'created_by'=>(int)$user['id']];
        }
    }

    // delete removed refs only for owner; admin can delete own
    foreach ($existing as $id => $row) {
        if (isset($keep[(int)$id])) continue;
        if ($isOwner || (int)$row['created_by'] === (int)$user['id']) {
            $pdo->prepare('DELETE FROM kvl_refs WHERE id=?')->execute([(int)$id]);
        }
    }
}

function kvl_plan_hours(string $label): int
{
    $label = strtolower(trim($label));
    if ($label === '' || strpos($label, 'lifetime') !== false) {
        return 87600; // 10 years, dashboard treats duration as hours
    }
    if (preg_match('/^\s*(\d+)\s*h(?:ours?)?\b/i', $label, $m)) {
        return max(1, (int) $m[1]);
    }
    if (preg_match('/(\d+)\s*(day|week|month)/i', $label, $m)) {
        $n = max(1, (int) $m[1]);
        $unit = strtolower($m[2]);
        if ($unit === 'week') return $n * 168;
        if ($unit === 'month') return $n * 720;
        return $n * 24;
    }
    if (preg_match('/^\s*(\d+)\s*$/', $label, $m)) {
        return max(1, (int) $m[1]);
    }
    return 24;
}

/**
 * Mirror loader keys into the dashboard's keys_code table. Keeps the loader
 * UI/bot untouched while making key validation identical to the dashboard.
 * Generation fields are synced; devices and a real expiry are never reset.
 */
function kvl_sync_keys_code(array $keys, array $user): void
{
    $pdo = kvl_db();
    $username = strtolower(kvl_str($user['username'] ?? 'owner', 25));
    $now = gmdate('Y-m-d H:i:s');

    try {
        if (!$pdo->query('SELECT 1 FROM keys_code LIMIT 1')) {
            return;
        }
    } catch (Throwable $e) {
        return; // local installs without the dashboard table
    }

    $codes = [];
    foreach ($keys as $key) {
        if (!is_array($key)) continue;
        $code = strtoupper(kvl_str($key['code'] ?? '', 80));
        if ($code === '' || !preg_match('/^[A-Z0-9_-]{6,80}$/', $code)) continue;
        $codes[] = $code;

        $hours = kvl_plan_hours(kvl_str($key['planLabel'] ?? '', 60));
        $max = max(1, kvl_int($key['max'] ?? 1, 1, 1, 1000));
        $expiredState = strtolower(kvl_str($key['status'] ?? 'unused', 20)) === 'expired';

        try {
            $find = $pdo->prepare('SELECT expired_date FROM keys_code WHERE user_key = ? LIMIT 1');
            $find->execute([$code]);
            $existing = $find->fetch();
            if ($existing) {
                $st = $pdo->prepare(
                    'UPDATE keys_code SET game = ?, duration = ?, max_devices = ?, registrator = ?, updated_at = ? WHERE user_key = ?'
                );
                $st->execute(['PUBG', $hours, $max, $username, $now, $code]);
                if ($expiredState && !$existing['expired_date']) {
                    $pdo->prepare('UPDATE keys_code SET expired_date = ? WHERE user_key = ?')
                        ->execute(['2020-01-01 00:00:00', $code]);
                }
            } else {
                $st = $pdo->prepare(
                    'INSERT INTO keys_code (game, user_key, duration, expired_date, max_devices, devices, status, registrator, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, NULL, 1, ?, ?, ?)'
                );
                $st->execute([
                    'PUBG',
                    $code,
                    $hours,
                    $expiredState ? '2020-01-01 00:00:00' : null,
                    $max,
                    $username,
                    $now,
                    $now,
                ]);
            }
        } catch (Throwable $e) {
            error_log('[kvl] keys_code sync failed: ' . $e->getMessage());
        }
    }

    // Remove dashboard rows for keys deleted in the loader panel, otherwise
    // /connect keeps authorising them from keys_code even after revocation.
    $marks = $codes ? implode(',', array_fill(0, count($codes), '?')) : '';
    $sql = 'DELETE FROM keys_code WHERE registrator = ?'
         . ($marks !== '' ? " AND user_key NOT IN ($marks)" : '');
    try {
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$username], $codes));
    } catch (Throwable $e) {
        error_log('[kvl] keys_code prune failed: ' . $e->getMessage());
    }
}

function kvl_save_keys(array $keys, array $user, bool $isOwner): void
{
    $pdo = kvl_db();

    $owners = [];
    $created = [];
    $expires = [];
    foreach ($pdo->query('SELECT id, owner_id, created_at, expires_at FROM kvl_keys') as $row) {
        $owners[(string) $row['id']] = (int) $row['owner_id'];
        $created[(string) $row['id']] = (string) $row['created_at'];
        $expires[(string) $row['id']] = $row['expires_at'];
    }

    if ($isOwner) {
        $pdo->exec('DELETE FROM kvl_keys');
    } else {
        $pdo->prepare('DELETE FROM kvl_keys WHERE owner_id = ?')->execute([(int) $user['id']]);
    }

    $st = $pdo->prepare(
        'INSERT INTO kvl_keys (id, code, game, plan_label, devices, max_devices, status, created_label, owner_id, expires_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $seenId = [];
    $seenCode = [];
    foreach ($keys as $key) {
        if (!is_array($key)) {
            continue;
        }
        $id = kvl_int($key['id'] ?? 0, 0, 1);
        $code = strtoupper(kvl_str($key['code'] ?? '', 80));
        if ($id === 0 || $code === '' || !preg_match('/^[A-Z0-9_-]{6,80}$/', $code)) {
            continue;
        }
        if (isset($seenId[$id]) || isset($seenCode[$code])) {
            continue;
        }
        $seenId[$id] = true;
        $seenCode[$code] = true;

        $status = strtolower(kvl_str($key['status'] ?? 'unused', 20));
        if (!in_array($status, ['active', 'unused', 'expired'], true)) {
            $status = 'unused';
        }
        $ownerId = $isOwner && isset($owners[(string) $id]) ? $owners[(string) $id] : (int) $user['id'];

        $st->execute([
            $id,
            $code,
            'PUBG', // only game the native mod supports
            kvl_str($key['planLabel'] ?? '', 60),
            kvl_int($key['devices'] ?? 0, 0, 0, 1000),
            kvl_int($key['max'] ?? 1, 1, 1, 1000),
            $status,
            kvl_str($key['created'] ?? '', 40),
            $ownerId,
            $expires[(string) $id] ?? null,
            $created[(string) $id] ?? kvl_now(),
            kvl_now(),
        ]);
    }
    kvl_sync_keys_code($keys, $user);
}

/* ------------------------------ user shaping ------------------------------ */

function kvl_shape_user(array $row): array
{
    return [
        'id'     => (int) $row['id'],
        'name'   => (string) $row['username'],
        'role'   => kvl_role_label((string) $row['role']),
        'keys'   => 0,
        'saldo'  => (string) $row['role'] === 'owner' ? 'Unlimited' : (int) $row['saldo'],
        'status' => ((int) $row['status']) === 1 ? 'Active' : 'Banned',
    ];
}
