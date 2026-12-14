<!-- CREATE BY @KAMLESHMODZZ CHANNEL LINK @SRCWALA1 -->
# KAMLESH VIP PANEL — SETUP GUIDE (HINDI)

Ye guide isliye hai taaki koi bhi is ZIP ko use karke apna panel bana sake.

## 0) IMPORTANT (cPanel/paid hosting ke liye)
Is version me **MySQL support add kar diya gaya hai** (cPanel ke liye).

Aap 2 tareeke se chala sakte ho:
- **cPanel / paid hosting:** MySQL (recommended)
- **Render / VPS:** PostgreSQL (Neon) ya SQLite

> Agar hosting sirf MySQL deti hai, ab ye chalega.

---

## 1) ZIP me kya hai

- `server/public/` = **cPanel-ready web folder** (index.php + panel files)
- `server/src/` = backend core, schema, config loader
- `server/config.sample.php` = cPanel config sample
- `server/src/schema_mysql.sql` = MySQL schema (cPanel)
- `server/src/schema_pgsql.sql` = PostgreSQL schema
- `server/src/schema_sqlite.sql` = SQLite schema
- `Dockerfile`, `render.yaml` = Render deploy

---

## 2) cPanel (Paid hosting) par setup — STEP BY STEP

### Step 1: Domain/Subdomain ready karo
cPanel me domain ya subdomain banao (jaise `panel.yourdomain.com`).

### Step 2: ZIP upload karo
1. cPanel > **File Manager**
2. Domain ke folder me jao (jaise `public_html/panel` ya subdomain folder)
3. ZIP upload karo
4. Extract karo

### Step 3: Document Root sahi set karo (MOST IMPORTANT)
cPanel > **Domains** / **Subdomains** me document root is folder par set karo:

`.../server/public`

Example:
- agar project yahan extract hua: `/home/username/panel-project/`
- to document root hona chahiye: `/home/username/panel-project/server/public`

> Galat root (`server/` ya project root) set karoge to 404/blank aa sakta hai.

### Step 4: MySQL Database banao
cPanel > **MySQL® Database Wizard**:
1. Database banao (example: `cpuser_panel`)
2. User banao (example: `cpuser_panelu`)
3. Strong password set karo
4. User ko database par **ALL PRIVILEGES** do

Ye details note karo:
- DB Host: usually `localhost`
- DB Name
- DB User
- DB Password

### Step 5: config.php banao
1. `server/config.sample.php` ko copy karo
2. Naam rakho: `server/config.php`
3. Isko edit karo:

**File:** `server/config.php`
```php
return [
    'DB_HOST' => 'localhost',
    'DB_PORT' => '3306',
    'DB_NAME' => 'cpuser_panel',
    'DB_USER' => 'cpuser_panelu',
    'DB_PASS' => 'YOUR_DB_PASSWORD',

    // first install owner login
    'OWNER_USERNAME' => 'admin',
    'OWNER_PASSWORD' => 'StrongPass@123',
    'OWNER_NAME' => 'ADMIN',

    // bot webhook ke liye public domain
    'APP_BASE_URL' => 'https://panel.yourdomain.com',
];
```

### Step 6: PHP version/extensions
cPanel > **Select PHP Version**:
- PHP 8.1+ (8.2 recommended)
- Extensions ON: `pdo_mysql`, `mbstring`, `curl`, `json`, `openssl`

### Step 7: Permission
`server/writable` folder writable hona chahiye (755/775).

### Step 8: Open/Test
- `https://panel.yourdomain.com/api/health`
- `https://panel.yourdomain.com/` (login page)

Login: wahi jo `server/config.php` me OWNER_USERNAME / OWNER_PASSWORD diya.

---

## 3) Apna branding/owner kaise badle (exact)

> Best way: `server/config.php` me OWNER/URL set karo. Branding panel Settings se bhi ho jayegi.

### File: `server/src/bootstrap.php` (default values / fallback)
- Line 169: `kvl_env('OWNER_USERNAME', 'kamlesh')` → default username fallback
- Line 170: `kvl_env('OWNER_PASSWORD', 'kamlesh@123')` → default password fallback
- Line 171: `kvl_env('OWNER_NAME', 'Kamlesh')` → default owner name fallback
- Line 180: `'brand' => 'KAMLESH'` → default brand
- Line 181: `'tagline' => 'VIP PANEL'` → default tagline
- Line 182: `'contact' => '@KAMLESHMODZZ'` → default telegram
- Line 183: `'mod' => 'KAMLESH LOADER'` → default mod
- Line 184: `'floatText' => 'KAMLESH VIP • SAFE • FAST'` → default float text

### File: `web/index.html` (login page + settings UI defaults)
- Line 100: `https://t.me/KAMLESHMODZZ...` aur `Forgot password? @KAMLESHMODZZ`
  - Dono jagah `KAMLESHMODZZ` apne Telegram username se badlo.
- Line 717: `value="KAMLESH"` → brand
- Line 721: `value="VIP PANEL"` → tagline
- Line 725: `value="@KAMLESHMODZZ"` → telegram
- Line 729: `value="KAMLESH LOADER"` → mod name

### File: `web/app.js` (frontend default state)
- Line 81: `userName: "Kamlesh"`
- Line 82: `brand: "KAMLESH"`
- Line 83: `tagline: "VIP PANEL"`
- Line 84: `contact: "@KAMLESHMODZZ"`
- Line 85: `mod: "KAMLESH LOADER"`
- Line 86: `floatText: "KAMLESH VIP • SAFE • FAST"`

### File: `server/public/index.php` (bot messages me Telegram username)
- `@KAMLESHMODZZ` search karke apna username lagao (prices/help/account/owner replies me).

Search command:
```bash
grep -n "@KAMLESHMODZZ\|KAMLESH" server/src/bootstrap.php web/index.html web/app.js server/public/index.php
```

---

## 4) Bot setup (Telegram)

1. @BotFather se bot token lo
2. Panel login > Bot Board
3. Bot name, username, token, owner chat ID bharo
4. Save/Connect dabao
5. Telegram me `/start` bhejo

**Important:** `APP_BASE_URL` sahi public HTTPS domain hona chahiye (config.php me).

---

## 5) Database import (manual, optional)
Normal case me zarurat nahi (app auto table bana deta hai).

Agar manually karna ho:
- cPanel > phpMyAdmin > apna DB select karo > Import
- `server/src/schema_mysql.sql` import karo

---

## 6) Common issues

### 500 / blank page
- PHP 8+ nahi hai
- `pdo_mysql` extension off hai
- `server/config.php` galat hai
- document root `server/public` nahi hai

### Database connection failed
- DB_HOST/DB_NAME/DB_USER/DB_PASS galat
- DB user ko privileges nahi mile
- Host `localhost` ki jagah hosting ka DB host ho sakta hai (hosting details dekho)

### Login nahi ho raha
- Pehli install ke baad owner DB me save ho jata hai. config me password badalne se purana DB user auto-change nahi hoga.
- Naya install ke liye naya DB use karo, ya phpMyAdmin se `kvl_users` owner row reset karo.

### Bot kaam nahi kar raha
- Save/Connect dobara karo
- `APP_BASE_URL` sahi https URL ho
- token/chat ID sahi ho

---

## 7) Resell/Client ko dene se pehle
- `server/config.php` me client ka DB/owner details daalo
- default branding badlo
- bot token/chat ID client ka lagao
- `server/writable` writable rakho
