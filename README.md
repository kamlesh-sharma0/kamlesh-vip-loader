# KAMLESH VIP PANEL

Premium VipLoader-style licence panel, branded for **KAMLESH**.

## Contact

- Owner: @KAMLESHMODZZ
- Channel: @SRCWALA1

## Live

| Host | URL |
|---|---|
| Panel | https://kamlesh-vip-loader.onrender.com |
| Health | https://kamlesh-vip-loader.onrender.com/api/health |
| GitHub repo | https://github.com/kamlesh-sharma0/kamlesh-vip-loader |

## What works now (real backend)

- **Real login / register** (token auth, password hashing)
- Registration is **invite-only** (valid referral code required)
- **Real keys**: generate, copy, extend, delete, purge, export CSV
- **Real plans / pricing** saved in DB
- **Real users**: owner can add user (password set by owner), ban/unban, make owner
- **Real referrals**: owner generates one-use codes
- **Real settings**: branding, appearance, announcement, maintenance/float/safe toggles
- **Password change** from Settings → Account Security (rotates session token)
- Role rules: owner sees everything; admin/reseller see only their own keys
- Loader check endpoint: `GET /api/loader/check?key=YOUR_KEY`

## Stack

- Frontend: static HTML/CSS/JS (`web/`)
- Backend: plain PHP 8 + PDO (`server/`)
- DB: PostgreSQL on Neon (production) / SQLite locally
- Deploy: Docker web service on Render

## Local run

```sh
cd /data/user/0/ai.antigem/files/home/projects/kamlesh-vip-loader
OWNER_USERNAME=kamlesh OWNER_PASSWORD=kamlesh@123 OWNER_NAME=Kamlesh \
  SQLITE_PATH="$PWD/server/writable/app.sqlite" \
  php -S 127.0.0.1:8099 server/dev-server.php
```

Open http://127.0.0.1:8099

Default owner (first boot only):
- username: `kamlesh` (or `OWNER_USERNAME`)
- password: `kamlesh@123` (or `OWNER_PASSWORD`)

## Render + Neon deploy

Set env vars on Render:

- `DATABASE_URL` = Neon Postgres URL
- `OWNER_USERNAME` = owner login (default `kamlesh`)
- `OWNER_PASSWORD` = strong owner password (**set this**)
- `OWNER_NAME` = `Kamlesh`
- `LOADER_API_KEY` = optional secret for `/api/loader/check`

Health check: `/api/health`

## Notes

- Old demo v1 (localStorage-only) is preserved in git history.
- GitHub Pages demo is retired; only the Render service is supported.
- DB tables use `kvl_` prefix so they can safely coexist in a shared Neon DB.

© 2026 KAMLESH VIP PANEL


## Owner / Channel
- @KAMLESHMODZZ
- @SRCWALA1
