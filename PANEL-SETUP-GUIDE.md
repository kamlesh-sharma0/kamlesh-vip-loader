<!-- CREATE BY @KAMLESHMODZZ CHANNEL LINK @SRCWALA1 -->
# KAMLESH VIP PANEL — cPanel SETUP GUIDE (HINDI)

Ye package **cPanel / paid hosting** ke liye ready hai.  
Isme database **cPanel MySQL** me hi banega (Neon/Render ki zarurat nahi).

---

## 1) cPanel me kya chahiye

- PHP **8.1+** (8.2 best)
- MySQL Database
- PHP extensions: `pdo_mysql`, `mbstring`, `curl`, `json`, `openssl`

---

## 2) Step-by-step setup (cPanel)

### Step 1: ZIP upload
1. cPanel login karo.
2. **File Manager** open karo.
3. Apna domain folder open karo (jaise `public_html` ya subdomain folder).
4. Is ZIP ko upload karo.
5. ZIP ko **Extract** karo.

### Step 2: Domain ka Document Root set karo
cPanel > **Domains** / **Subdomains** me jao aur domain ka Document Root ye set karo:

`/home/CPANEL_USER/public_html/PROJECT_FOLDER/server/public`

Example:
- Project extract hua: `public_html/kamlesh-panel`
- To Document Root: `public_html/kamlesh-panel/server/public`

> Ye sabse important step hai.

### Step 3: MySQL Database banao (cPanel me)
cPanel > **MySQL® Database Wizard** open karo.

1. **Database name** banao  
   Example: `cpuser_panel`
2. **Database user (ID)** banao  
   Example: `cpuser_panelu`
3. **Password** banao (strong password)
4. User ko database par **ALL PRIVILEGES** do.

Ab ye 3 cheez note karo:
- DB Name = `cpuser_panel`
- DB User/ID = `cpuser_panelu`
- DB Password = jo tumne banaya

> Note: cPanel me naam ke aage prefix lagta hai (jaise `myid_...`). Poora naam use karna.

### Step 4: config.php me DB ID/password dalo
File Manager me jao:

`server/config.sample.php`

1. Is file ko copy karo.
2. Copy ka naam rakho: `config.php` (same `server/` folder me)
3. `server/config.php` edit karo aur apni details bharo:

```php
<?php
return [
    // cPanel MySQL details
    'DB_HOST' => 'localhost',
    'DB_PORT' => '3306',
    'DB_NAME' => 'cpuser_panel',      // yaha cPanel database name
    'DB_USER' => 'cpuser_panelu',     // yaha cPanel database user/ID
    'DB_PASS' => 'YOUR_DB_PASSWORD',  // yaha cPanel database password

    // Panel owner login (first install)
    'OWNER_USERNAME' => 'admin',
    'OWNER_PASSWORD' => 'StrongPass@123',
    'OWNER_NAME' => 'ADMIN',

    // Apna domain (bot webhook ke liye)
    'APP_BASE_URL' => 'https://yourdomain.com',
];
```

**Kahan kya dalna hai:**
- `DB_NAME` = cPanel ka Database Name
- `DB_USER` = cPanel ka Database Username/ID
- `DB_PASS` = cPanel ka Database Password
- `DB_HOST` = mostly `localhost` hi rahega (agar hosting alag host de to wahi)

### Step 5: PHP version/extension check
cPanel > **Select PHP Version**:
- PHP 8.1+ select karo
- `pdo_mysql` ON
- `mbstring` ON
- `curl` ON
- `json` ON
- `openssl` ON

### Step 6: Permission
`server/writable` folder ko writable permission do (755/775).

### Step 7: Panel open karo
Browser me open karo:
- `https://yourdomain.com/` (login page)
- `https://yourdomain.com/api/health` (health check)

Login:
- Username = `OWNER_USERNAME` (config.php wala)
- Password = `OWNER_PASSWORD` (config.php wala)

---

## 3) Bot connect (Telegram)

1. @BotFather se bot token lo.
2. Panel login karo > **Bot Board**.
3. Bot name, username, token, owner chat ID bharo.
4. **Save/Connect** dabao.
5. Telegram me bot ko `/start` bhejo.

> `server/config.php` me `APP_BASE_URL` me apna sahi domain hona chahiye (`https://...`).

---

## 4) Branding / naam kaise badle

### A. Sabse easy
Panel login ke baad **Settings** page se brand/tagline/contact/mod name change kar do.

### B. Code/config me default badlna ho

#### `server/config.php`
- `OWNER_USERNAME` = apna admin username
- `OWNER_PASSWORD` = apna password
- `OWNER_NAME` = apna naam
- `APP_BASE_URL` = apna domain

#### `server/src/bootstrap.php` (fallback defaults)
- Line 169: `'kamlesh'` → default owner username
- Line 170: `'kamlesh@123'` → default owner password
- Line 171: `'Kamlesh'` → default owner name
- Line 180: `'KAMLESH'` → default brand
- Line 181: `'VIP PANEL'` → default tagline
- Line 182: `'@KAMLESHMODZZ'` → default Telegram
- Line 183: `'KAMLESH LOADER'` → default mod name
- Line 184: `'KAMLESH VIP • SAFE • FAST'` → default float text

#### `web/index.html` (login/settings UI default text)
- Line 100: `KAMLESHMODZZ` (2 jagah) → apna Telegram
- Line 717: `KAMLESH` → apna brand
- Line 721: `VIP PANEL` → apna tagline
- Line 725: `@KAMLESHMODZZ` → apna Telegram
- Line 729: `KAMLESH LOADER` → apna mod name

#### `web/app.js` (frontend default)
- Line 81: `Kamlesh`
- Line 82: `KAMLESH`
- Line 83: `VIP PANEL`
- Line 84: `@KAMLESHMODZZ`
- Line 85: `KAMLESH LOADER`
- Line 86: `KAMLESH VIP • SAFE • FAST`

#### Bot message me Telegram username
`server/public/index.php` me `@KAMLESHMODZZ` search karke apna username daal do.

---

## 5) Agar manual database import karna ho (optional)

Normal me zarurat nahi. App khud tables bana deta hai.

Phir bhi manual karna ho:
1. cPanel > **phpMyAdmin**
2. Apna database select karo
3. **Import** tab
4. `server/src/schema_mysql.sql` select karke import karo

---

## 6) Common problem

### Database connection error
- `server/config.php` me DB_NAME / DB_USER / DB_PASS galat hai.
- cPanel ka poora DB name/user use karo (prefix ke saath).
- DB user ko database par ALL PRIVILEGES diya hai ya nahi check karo.

### 404 / blank page
- Document Root `server/public` par set nahi hai.
- PHP version 8.1+ nahi hai.
- `pdo_mysql` extension off hai.

### Login nahi ho raha
- Pehli install me jo owner create hua, wahi DB me save ho jata hai.
- Config me password badalne se purana DB user auto change nahi hota.
- Naya install test karna hai to naya DB use karo.

### Bot reply nahi de raha
- Bot Board me Save/Connect dobara karo.
- `APP_BASE_URL` sahi domain ho.
- Bot token aur owner chat ID sahi ho.

---

## 7) Client ko dene se pehle checklist

- [ ] Client ka MySQL DB bana diya
- [ ] `server/config.php` me client DB details dali
- [ ] Owner username/password set kiya
- [ ] `APP_BASE_URL` client domain set kiya
- [ ] Brand/Telegram name change kiya
- [ ] Bot token/chat ID client ka dala
