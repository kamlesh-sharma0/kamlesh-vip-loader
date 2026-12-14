# KAMLESH VIP PANEL — Live UI Demo

Premium VipLoader-style licence panel UI, branded for **KAMLESH**.

Live: **https://kamlesh-vip-loader.onrender.com**

Backup: https://kamlesh-sharma0.github.io/kamlesh-vip-loader/

## What is this

The first **UI demo** of the panel — light premium theme, blue accent, mobile-first.
All data is mock data stored in the browser (`localStorage`), so every visit is safe
to test. The real backend (accounts, keys, database, loader API) comes next.

## Screens

- Login / Sign up (demo — any username/password works)
- Dashboard — saldo, stats, key generator with live price, recent keys
- Keys — search, status filters, copy, extend, delete, CSV export
- Owner Control Hub — purge keys, reset devices, batch extend, announcements
- Pricing Manager — editable PKR plans, currency switcher
- Users — owner/admin/reseller, ban/unban, make owner
- Referrals — one-use code generator
- Settings — Appearance Studio (logo, accent colour, text size, font, live preview),
  branding, contact, mod name, maintenance / floating text / safe mode

## Run locally

```sh
python3 -m http.server 8093
```

Open http://localhost:8093

Demo login: any username/password (`kamlesh` / `demo123` is prefilled).

## Next phase

CodeIgniter 4 backend + Neon PostgreSQL, then deploy on Render as
`kamlesh-vip-loader.onrender.com`. Need the Render service and Neon
`DATABASE_URL` to complete it.

---

© 2026 KAMLESH VIP PANEL · UI demo only
