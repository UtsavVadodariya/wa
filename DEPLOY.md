# EASYWAY Panel — Hostinger Deployment Guide

End-to-end deploy guide jo Hostinger shared hosting (hPanel) ke liye banayi gayi hai.
**Time required:** ~30 minutes for first deploy.

---

## Pre-requisites

- Hostinger account with **Premium / Business / Cloud** plan (any tier with MySQL + PHP 8+)
- Domain pointed to Hostinger: `easywayitsolutions.com`
- FTP client (FileZilla) — optional, you can use hPanel's File Manager
- Local copy of the `panel/` folder (this repository)

---

## Step 1 — Create Subdomain

1. Login to **hPanel** (your Hostinger control panel)
2. Left sidebar → **Domains → Subdomains**
3. Click **Create Subdomain**
   - Subdomain: `panel`
   - Domain: `easywayitsolutions.com`
   - Document root: leave default (`/public_html/panel`)
4. Click **Create**
5. Subdomain ready: `panel.easywayitsolutions.com` → serves from `/public_html/panel/`

> Hostinger automatically issues a free Let's Encrypt SSL within 5–30 min.
> You can force HTTPS later (Step 8).

---

## Step 2 — Create MySQL Database

1. hPanel → **Databases → Management** (or "MySQL Databases")
2. Click **Create New Database**
   - Database name: `easyway_panel` (hPanel will prefix it, e.g. `u123456_easyway_panel`)
   - Username: `easyway_user` (prefixed similarly, e.g. `u123456_easyway_user`)
   - Password: generate a **strong** one (min 16 chars, mixed) — **SAVE IT**
3. Click **Create**
4. Note down the **3 values** (full DB name with prefix, full username with prefix, password) — needed in Step 4

---

## Step 3 — Upload Files

### Option A: hPanel File Manager (easiest)

1. ZIP your local `panel/` folder (right-click → Send to → Compressed)
2. hPanel → **Files → File Manager**
3. Navigate to `/public_html/panel/`
4. Click **Upload** → upload your `panel.zip`
5. Right-click `panel.zip` → **Extract** → extract into current directory
6. Make sure files land at `/public_html/panel/index.php` (NOT `/public_html/panel/panel/index.php`)
7. Delete `panel.zip` after extract

### Option B: FTP (FileZilla)

1. hPanel → **Files → FTP Accounts** → note host / username / password
2. Connect via FileZilla
3. Navigate to `/public_html/panel/` on remote
4. Upload entire local `panel/` folder contents (NOT the folder itself)

### Verify

After upload, this URL should show a 403 or "DB connection failed":
```
https://panel.easywayitsolutions.com/install.php
```
(403 = good, .htaccess working. DB error = good, expected before config.)

---

## Step 4 — Configure App

1. File Manager → navigate to `/public_html/panel/config/`
2. Open `config.php` → **Edit**
3. Replace values:

```php
'db' => [
    'host'    => 'localhost',                    // usually correct on Hostinger
    'port'    => 3306,
    'name'    => 'u123456_easyway_panel',        // YOUR full DB name from Step 2
    'user'    => 'u123456_easyway_user',         // YOUR full username
    'pass'    => 'YOUR_STRONG_PASSWORD',         // YOUR password
    'charset' => 'utf8mb4',
],

'app' => [
    'name'      => 'EASYWAY Panel',
    'base_url'  => 'https://panel.easywayitsolutions.com',   // your subdomain, HTTPS
    'timezone'  => 'Asia/Kolkata',
    'env'       => 'production',                  // IMPORTANT: changed from development
],

'security' => [
    'app_key'      => 'paste-a-random-32-char-string-here-xyz9876543',   // generate fresh
    'session_name' => 'easyway_sess',
    'session_ttl'  => 8 * 60 * 60,
],

'cron' => [
    'token' => 'another-random-20+-char-string-for-cron-auth-xyz123',   // generate fresh
],
```

> **Generate random strings:** use any password generator (1Password, Bitwarden, or
> `openssl rand -hex 24` if you have a terminal). Don't reuse — fresh per environment.

4. **Save** the file.

---

## Step 5 — Run the Installer

1. Browser me kholo:
   ```
https://panel.easywayitsolutions.com/install.php   
   ```
2. Form bhar do:
   - **Your Name:** e.g. "Harshl"
   - **Email:** your login email (e.g. `katakiyaharshl001@gmail.com`)
   - **Password:** strong password for login (min 6, recommend 12+)
   - **Partner Name:** e.g. "Harshl" (linked to your user account)
3. Click **Install & Create Admin**
4. Success message dikhna chahiye → "Done! Admin user create ho gaya."

---

## Step 6 — Delete the Installer (CRITICAL)

1. File Manager → `/public_html/panel/install.php`
2. Right-click → **Delete**
3. Confirm deletion

> **Kyun?** Agar koi `install.php` URL access kare to wo `?force=1` se naya admin create kar sakta hai. Production me ye file rakhna risk hai.

---

## Step 7 — Login Test

1. Open: `https://panel.easywayitsolutions.com/login.php`
2. Email + password jo Step 5 me set kiya tha → Login
3. Dashboard kholna chahiye 👋

---

## Step 8 — Force HTTPS (optional but recommended)

1. hPanel → **Domains → SSL** → verify "Active" for `panel.easywayitsolutions.com`
2. hPanel → **Domains → Force HTTPS** → enable for subdomain
3. Test: visit `http://panel.easywayitsolutions.com` → should auto-redirect to `https://`

---

## Step 9 — Setup Cron for Monthly Interest

1. hPanel → **Advanced → Cron Jobs**
2. Click **Create**
3. Fill in:
   - **Type:** Custom
   - **Minute:** `0`
   - **Hour:** `2`
   - **Day:** `1`
   - **Month:** `*`
   - **Day of Week:** `*`
   - **Command:**
     ```bash
     /usr/bin/curl -s "https://panel.easywayitsolutions.com/cron/monthly_interest.php?token=PASTE_YOUR_CRON_TOKEN_HERE"
     ```
   Replace `PASTE_YOUR_CRON_TOKEN_HERE` with **same token** from `config.php` Step 4.
4. Click **Create**

This runs **1st of every month at 2 AM** — credits interest based on previous month's closing balance.

### Test the cron manually

Visit (replace token):
```
https://panel.easywayitsolutions.com/cron/monthly_interest.php?token=YOUR_TOKEN
```

Plain text output dikhega:
```
EASYWAY Partner Interest Cron
==============================
Run time:  2026-06-01 02:00:14
Period:    2026-05
Rate:      1.5%
...
```

Or use **Settings → Interest Runs → Run Now** UI for manual one-off runs.

---

## Step 10 — Final Smoke Test

Click through each module:
- [ ] **Dashboard** — KPI cards load, no errors
- [ ] **Leads** — add a test lead, change status, add note, add followup
- [ ] **Follow-ups** — see test followup in correct tab, reschedule works
- [ ] **Accounts** — add a credit + expense transaction
- [ ] **Partners** — current balance shows correctly
- [ ] **Settings → Interest Runs** — manual run works, log shows entry

Delete test data once verified.

---

## Updating Later

When you (or Claude) make changes to the panel:

1. Edit files locally
2. ZIP only the changed files (or whole `panel/`)
3. Upload via File Manager → extract → overwrite
4. `config/config.php` is in `.gitignore` — **never overwrite** it on prod
5. **Schema changes:** if `sql/schema.sql` updates with new tables/columns, run manual ALTER queries via hPanel → **Databases → phpMyAdmin**. (Or write a separate migration SQL file.)

---

## Backups

**Recommended schedule:**
- hPanel → **Files → Backups** → enable daily auto-backup (Hostinger Premium+ included)
- **Monthly export:** hPanel → phpMyAdmin → select DB → **Export** → SQL → download .sql file → store offline

Also export when:
- Before any major panel update
- Before changing interest rate or running mass operations

---

## Troubleshooting

### "DB connection failed"
- Re-check `config/config.php` DB name/user/pass — must include hPanel prefix (e.g. `u123456_`)
- hPanel → Databases → verify DB exists and user has access

### "419 CSRF token mismatch"
- Refresh page and try again. If persists, browser cookies might be blocked — clear `easyway_sess` cookie.

### "500 Internal Server Error"
- File Manager → check file permissions: folders should be `755`, files `644`
- hPanel → **Advanced → Error Pages** or check `error_log` via File Manager

### Cron not running
- hPanel → Cron Jobs → check last execution time
- Test the URL manually in browser (with token)
- Check cron output: hPanel may show last output, or check email if you set notification email in cron settings

### "Page already installed" on installer
- Means schema is loaded + admin exists. Don't run installer — just login normally.

---

## Security Checklist

- [x] `install.php` deleted after first run
- [x] `env: production` in config (errors not exposed)
- [x] HTTPS forced (Step 8)
- [x] Strong DB password (Step 2)
- [x] Strong cron token (Step 4)
- [x] Fresh `app_key` (Step 4)
- [x] `.htaccess` blocks `config/`, `includes/`, `sql/`
- [x] Backups enabled (above)

---

## Quick Reference

| Thing | Where |
|---|---|
| Panel URL | https://panel.easywayitsolutions.com |
| Login | /login.php |
| Install (delete after use) | /install.php |
| Cron URL | /cron/monthly_interest.php?token=… |
| Config | /public_html/panel/config/config.php |
| Database | hPanel → Databases → phpMyAdmin |

---

Banaya gaya 🚀 — koi issue ho to debug me help chahiye to local logs check karke bhejna.
