-- OWNER: @KAMLESHMODZZ | CHANNEL: @SRCWALA1
-- KAMLESH VIP PANEL — PostgreSQL schema (Render + Neon production)
CREATE TABLE IF NOT EXISTS kvl_meta (
  k TEXT PRIMARY KEY,
  v TEXT
);

CREATE TABLE IF NOT EXISTS kvl_users (
  id BIGSERIAL PRIMARY KEY,
  username TEXT NOT NULL UNIQUE,
  fullname TEXT NOT NULL DEFAULT '',
  email TEXT,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'reseller',
  status INTEGER NOT NULL DEFAULT 1,
  saldo BIGINT NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  updated_at TEXT
);

CREATE TABLE IF NOT EXISTS kvl_tokens (
  token_hash TEXT PRIMARY KEY,
  user_id BIGINT NOT NULL,
  created_at TEXT NOT NULL,
  expires_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS kvl_tokens_user ON kvl_tokens(user_id);

CREATE TABLE IF NOT EXISTS kvl_attempts (
  id BIGSERIAL PRIMARY KEY,
  username TEXT NOT NULL,
  ip TEXT NOT NULL,
  attempted_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS kvl_attempts_lookup ON kvl_attempts(username, ip, attempted_at);


-- CONTACT: @KAMLESHMODZZ
-- CHANNEL: @SRCWALA1
CREATE TABLE IF NOT EXISTS kvl_settings (
  skey TEXT PRIMARY KEY,
  svalue TEXT
);

CREATE TABLE IF NOT EXISTS kvl_plans (
  id BIGINT PRIMARY KEY,
  hours INTEGER NOT NULL DEFAULT 0,
  label TEXT NOT NULL DEFAULT '',
  tag TEXT NOT NULL DEFAULT '',
  per BIGINT NOT NULL DEFAULT 0,
  sort_order INTEGER NOT NULL DEFAULT 0
);

-- OWNER: @KAMLESHMODZZ | CHANNEL: @SRCWALA1
CREATE TABLE IF NOT EXISTS kvl_keys (
  id BIGINT PRIMARY KEY,
  code TEXT NOT NULL UNIQUE,
  game TEXT NOT NULL DEFAULT 'BGMI',
  plan_label TEXT NOT NULL DEFAULT '',
  devices INTEGER NOT NULL DEFAULT 0,
  max_devices INTEGER NOT NULL DEFAULT 1,
  status TEXT NOT NULL DEFAULT 'unused',
  created_label TEXT NOT NULL DEFAULT '',
  owner_id BIGINT NOT NULL,
  expires_at TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT
);
CREATE INDEX IF NOT EXISTS kvl_keys_owner ON kvl_keys(owner_id);
CREATE INDEX IF NOT EXISTS kvl_keys_code ON kvl_keys(code);

-- OWNER: @KAMLESHMODZZ | CHANNEL: @SRCWALA1
CREATE TABLE IF NOT EXISTS kvl_refs (
  id BIGINT PRIMARY KEY,
  code TEXT NOT NULL UNIQUE,
  role TEXT NOT NULL DEFAULT 'reseller',
  saldo BIGINT NOT NULL DEFAULT 0,
  days INTEGER NOT NULL DEFAULT 30,
  used INTEGER NOT NULL DEFAULT 0,
  max_uses INTEGER NOT NULL DEFAULT 1,
  created_label TEXT NOT NULL DEFAULT '',
  created_by BIGINT,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS kvl_history (
  id BIGSERIAL PRIMARY KEY,
  user_id BIGINT,
  action TEXT NOT NULL,
  info TEXT,
  created_at TEXT NOT NULL
);
