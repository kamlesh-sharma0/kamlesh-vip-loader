<!-- CREATE BY @KAMLESHMODZZ CHANNEL LINK @SRCWALA1 -->
# KAMLESH VIP PANEL — SETUP GUIDE (HINDI)

Ye guide isliye hai taaki koi bhi is ZIP/file ko use karke apna panel bana sake.

## 1) Is project me kya-kya hai

- `web/` = Panel ka frontend (HTML/CSS/JS)
- `server/public/index.php` = Main backend API + bot webhook
- `server/src/bootstrap.php` = Database connect, default settings, owner seed
- `server/src/schema_sqlite.sql` = SQLite database schema
- `server/src/schema_pgsql.sql` = PostgreSQL/Neon schema
- `docker/` + `Dockerfile` + `render.yaml` = Render deploy files
- `server/dev-server.php` = Local run file

**Important:** Ye project abhi **SQLite** aur **PostgreSQL (Neon)** support karta hai. **MySQL support nahi hai**.

---

## 2) Sabse pehle kya change kare (apna panel banane ke liye)

Niche exact file, line number, abhi kya likha hai, aur kya likhna hai diya hai.

### A. Owner login / default panel name (sabse important)
**File:** `server/src/bootstrap.php`

- **Line 109**
  - Abhi: `$username = strtolower(trim((string) (getenv('OWNER_USERNAME') ?: 'kamlesh')));`
  - Badlo: `kamlesh` ki jagah apna owner username likho.
  - Example: `$username = strtolower(trim((string) (getenv('OWNER_USERNAME') ?: 'apnauser')));`

- **Line 110**
  - Abhi: `$password = (string) (getenv('OWNER_PASSWORD') ?: 'kamlesh@123');`
  - Badlo: `kamlesh@123` ki jagah strong password.
  - Example: `$password = (string) (getenv('OWNER_PASSWORD') ?: 'ApnaStrongPass@123');`

- **Line 111**
  - Abhi: `$fullname = trim((string) (getenv('OWNER_NAME') ?: 'Kamlesh')) ?: 'Kamlesh';`
  - Badlo: `Kamlesh` ki jagah apna naam.

- **Line 120-124 (default branding)**
  - Line 120: `'brand'        => 'KAMLESH',`  → apna brand
  - Line 121: `'tagline'      => 'VIP PANEL',` → apna tagline
  - Line 122: `'contact'      => '@KAMLESHMODZZ',` → apna Telegram username
  - Line 123: `'mod'          => 'KAMLESH LOADER',` → apna mod name
  - Line 124: `'floatText'    => 'KAMLESH VIP • SAFE • FAST',` → apna text

> Note: Ye defaults pehli baar database banne par use hote hain. Agar DB pehle se bana hai to panel Settings se bhi change kar sakte ho.

### B. Login page forgot-password Telegram link
**File:** `web/index.html`

- **Line 100**
  - Abhi: `https://t.me/KAMLESHMODZZ?text=...` aur `Forgot password? @KAMLESHMODZZ`
  - Badlo: `KAMLESHMODZZ` ki jagah apna Telegram username (2 jagah same line me).

### C. Settings page default branding
**File:** `web/index.html`

- **Line 717**: `value="KAMLESH"` → apna brand
- **Line 721**: `value="VIP PANEL"` → apna tagline
- **Line 725**: `value="@KAMLESHMODZZ"` → apna Telegram
- **Line 729**: `value="KAMLESH LOADER"` → apna mod name

### D. Frontend default state (JS)
**File:** `web/app.js`

- **Line 82**: `userName: "Kamlesh",` → apna naam
- **Line 83**: `brand: "KAMLESH",` → apna brand
- **Line 84**: `tagline: "VIP PANEL",` → apna tagline
- **Line 85**: `contact: "@KAMLESHMODZZ",` → apna Telegram
- **Line 86**: `mod: "KAMLESH LOADER",` → apna mod name
- **Line 87**: `floatText: "KAMLESH VIP • SAFE • FAST",` → apna text

### E. Page title / browser tab name
**File:** `web/index.html`

- Title line me `KAMLESH` likha ho to apna brand kar do. (Search karo: `KAMLESH VIP`)

### F. Bot owner/contact text (agar bot me apna naam/telegram chahiye)
**File:** `server/public/index.php`

Is file me `@KAMLESHMODZZ` search karo aur apna Telegram username daal do. Example jagah:
- `kvl_bot_prices_text()` me owner line
- `kvl_bot_help_text()` me owner line
- `kvl_bot_account_text()` me owner line
- bot callback/text replies me `@KAMLESHMODZZ`

Search command (local PC/termux):
```bash
grep -n "@KAMLESHMODZZ" server/public/index.php web/index.html web/app.js server/src/bootstrap.php
```

---

## 3) Local PC/Termux par kaise chalaye (testing)

```bash
cd kamlesh-vip-loader
OWNER_USERNAME=apnauser OWNER_PASSWORD='ApnaStrongPass@123' OWNER_NAME='Apna Naam' \
SQLITE_PATH="$PWD/server/writable/app.sqlite" \
php -S 127.0.0.1:8099 server/dev-server.php
```

Browser me open karo: `http://127.0.0.1:8099`

Default login wahi hoga jo tumne env me diya.

---

## 4) Render + Neon par deploy (recommended, easy)

### Step 1: Neon database
1. https://neon.tech par account banao.
2. New project/database banao.
3. Connection string copy karo (Postgres URL). Ye `DATABASE_URL` hoga.
   - Example: `postgresql://user:pass@host/dbname?sslmode=require`

### Step 2: GitHub
1. Apna GitHub repo banao.
2. Is project ko upload/push karo.

### Step 3: Render
1. https://render.com par login.
2. New + > Web Service.
3. GitHub repo connect karo.
4. Environment = Docker (repo me Dockerfile hai).
5. Env vars add karo:

| Key | Value |
|---|---|
| `DATABASE_URL` | Neon ka Postgres URL |
| `OWNER_USERNAME` | apna owner username |
| `OWNER_PASSWORD` | apna strong password |
| `OWNER_NAME` | apna naam |
| `APP_BASE_URL` | `https://your-service.onrender.com` (bot webhook ke liye) |

6. Deploy karo.
7. URL open karo: `https://your-service.onrender.com`
8. Health check: `https://your-service.onrender.com/api/health`

---

## 5) Paid hosting / cPanel par kaise lagaye

Ye tab kaam karega jab hosting me **PHP 8+** ho aur **PostgreSQL** use kar sako (ya Neon external Postgres). 
Agar hosting sirf MySQL deti hai, to ye code direct MySQL par nahi chalega.

### Step 1: ZIP upload
1. cPanel login karo.
2. **File Manager** open karo.
3. `public_html` ya apne domain folder me ZIP upload karo.
4. ZIP Extract karo.

### Step 2: Document root set karo
Best option:
- cPanel > Domains/Subdomains me domain ka **Document Root** is folder par set karo:
  `.../kamlesh-vip-loader/server/public`

Isse `server/public/index.php` direct run hoga aur API bhi kaam karegi.

### Step 3: PHP version
- cPanel > Select PHP Version me **PHP 8.1 ya 8.2/8.3** select karo.
- Extensions enable: `pdo_pgsql`, `pgsql`, `mbstring`, `json`, `curl`.

### Step 4: Database
Option A (best): Neon Postgres use karo
- Neon se `DATABASE_URL` lo.
- cPanel env me set karo.

Option B: Hosting ka PostgreSQL (agar available ho)
- cPanel > PostgreSQL Databases
- DB + user banao
- URL banao:
  `postgresql://DBUSER:DBPASS@localhost:5432/DBNAME`

### Step 5: Env vars set karo
cPanel me jagah-jagah naam alag hota hai:
- PHP Selector > Variables
- ya Apache `.htaccess` (agar allowed ho)

`.htaccess` example (`server/public/.htaccess` me add kar sakte ho):
```apache
SetEnv DATABASE_URL "postgresql://user:pass@host:5432/dbname?sslmode=require"
SetEnv OWNER_USERNAME "apnauser"
SetEnv OWNER_PASSWORD "ApnaStrongPass@123"
SetEnv OWNER_NAME "Apna Naam"
SetEnv APP_BASE_URL "https://yourdomain.com"
```

**Dhyan:** `.htaccess` me password daloge to file secure rakhna.

### Step 6: Writable folder permission
`server/writable` folder ko write permission do (755/775).

### Step 7: Test
- `https://yourdomain.com/api/health` open karo.
- Login page open karo.
- Owner username/password se login karo.

---

## 6) Bot kaise connect kare

1. Telegram me @BotFather se bot banao aur token lo.
2. Apna Telegram chat ID nikalo.
3. Panel login karo > **Bot Board**.
4. Bot name, username, token, owner chat ID daalo.
5. **Save/Connect** dabao.
6. Bot me `/start` bhejo.

Bot webhook URL is format me set hota hai:
`https://YOUR-DOMAIN/api/bot/webhook?bot_id=BOT_ID`

Isliye `APP_BASE_URL` sahi hona chahiye.

---

## 7) Database/SQL files ka use

- `server/src/schema_sqlite.sql` = local SQLite ke liye.
- `server/src/schema_pgsql.sql` = Postgres/Neon ke liye.

Normal case me manually SQL chalane ki zarurat nahi, app khud table bana deta hai (`bootstrap.php` migrate/seed).
Agar manually karna ho to Neon SQL editor me `schema_pgsql.sql` run kar sakte ho.

---

## 8) Common problems

### Login nahi ho raha
- `OWNER_USERNAME` / `OWNER_PASSWORD` env sahi hai?
- Agar DB pehle se bana tha, purana owner password wahi rahega. Naya password env se tabhi set hota hai jab pehli baar owner create hota hai.
- Reset ke liye DB me user delete/reset karna padega (carefully).

### Bot reply nahi de raha
- Bot Board me token/chat ID sahi?
- Save/Connect dobara karo.
- `APP_BASE_URL` public HTTPS hona chahiye.
- `https://YOUR-DOMAIN/api/health` check karo.

### cPanel me blank/error
- PHP version 8+?
- `pdo_pgsql` extension enabled?
- Document root `server/public` hai?
- `server/writable` writable hai?

### MySQL hosting hai
- Is code me MySQL support nahi hai. Neon Postgres free use karo aur `DATABASE_URL` me Neon URL do.

---

## 9) Safe rehne ke tips

- Default password mat chhodo.
- `DATABASE_URL` kisi ko mat do.
- Bot token kisi ko mat do.
- Render env vars me secrets rakho, code me hardcode mat karo.

