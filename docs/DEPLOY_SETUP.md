# cPanel Git Deployment Setup (`dev` → `main` → Live)

The live ERP runs from `/home/USERNAME/furniture-erp` (or your live subdomain root such as `/home/logeachi/app.rahimaenterprise.com`), separate from cPanel's Git clone folder (`/home/USERNAME/repositories/furniture-erp`).

> **Safety Rules**
> - **Work on `dev`, release from `main`:** All daily edits happen on `dev`. Only tested code is merged and pushed to `main`.
> - **Public Repository:** Never commit `.env`, passwords, API keys, or customer data/backups.
> - **Live Data Protection:** `rsync` excludes `.env`, `storage/`, `vendor/`, `public/storage`, and `bootstrap/cache/*` (without `--delete-excluded`), so live credentials, customer uploads, invoices, backups, and logs are **never overwritten or deleted**.
> - **Automatic Safety Backup:** Every deploy automatically runs `php artisan erp:backup-local --type=db` *before* running migrations, and aborts immediately if the backup fails.

---

## 1. One-Time Setup

### Step A — Set `DEPLOYPATH` Once in `.cpanel.yml`
Open `.cpanel.yml` line 10 and replace `USERNAME` with your real cPanel username (and folder name if your live site runs inside your subdomain folder):

```yaml
# Standard layout:
- export DEPLOYPATH=/home/your_cpanel_user/furniture-erp

# Or if your live ERP runs directly inside app.rahimaenterprise.com:
- export DEPLOYPATH=/home/logeachi/app.rahimaenterprise.com
```
Commit and push that one-line change to `main` (and `dev`).

### Step B — Connect cPanel "Git™ Version Control"
1. Log in to **cPanel → Files → Git™ Version Control → Create**.
2. Keep **Clone a Repository** toggled **ON**.
3. Fill in:
   - **Clone URL:** `https://github.com/codemiles/furniture-managemnet-system.git`
   - **Repository Path:** `/home/USERNAME/repositories/furniture-erp`
   - **Repository Name:** `furniture-erp`
4. Click **Create**.
5. Click **Manage** next to `furniture-erp` → verify **Checked-Out Branch** is **`main`** → click **Update**.

---

## 2. Normal Release Steps (Every Update)

### On Your Computer (`dev` → `main`)
1. Develop and test on the `dev` branch:
   ```bash
   git checkout dev
   # make changes...
   npm run build
   php vendor/bin/pint
   php artisan test
   git add -A
   git commit -m "Describe your update"
   git push origin dev
   ```
   *(Always commit `public/build` whenever CSS or JS changes, because cPanel does not run Node.js.)*

2. Merge `dev` into `main` and push:
   ```bash
   git checkout main
   git merge dev
   git push origin main
   git checkout dev
   ```

### On cPanel (2 Clicks)
1. Open **cPanel → Git™ Version Control → `furniture-erp` → Manage → Pull or Deploy** tab.
2. Click **Update from Remote** (pulls the latest `main` commit from GitHub).
3. Click **Deploy HEAD Commit**.

What happens automatically during **Deploy HEAD Commit**:
1. `rsync` copies the new code and `public/build` into `$DEPLOYPATH` without touching `.env`, `storage/`, `vendor/`, or `public/storage`.
2. `scripts/deploy.sh` puts the ERP in brief maintenance mode (`artisan down --retry=30`).
3. Takes a fresh safety database backup (`php artisan erp:backup-local --type=db`).
4. Runs `composer install --no-dev --optimize-autoloader --no-interaction`.
5. Runs `php artisan migrate --force` (safe additive migrations only).
6. Rebuilds caches (`optimize:clear`, `optimize`, `filament:optimize`, `icons:cache`).
7. Brings the ERP back online (`artisan up`), logs the deploy, updates the version label in **My Profile** (Super Admin), and sends an ERP notification (`"New version deployed"`).

---

## 3. One-Time Live Step: Set Next Invoice Number Start (e.g. `INV-5246`)

Existing orders (`INV-0001`, …) keep their exact invoice numbers. To jump the next new order to `INV-5246` (then `INV-5247`, `INV-5248`, …), run this once in cPanel Terminal after deploying:

```bash
cd /home/logeachi/app.rahimaenterprise.com
# 1. Preview first (changes nothing)
/opt/alt/php83/usr/bin/php artisan erp:set-invoice-start 5246 --dry-run

# 2. Apply once confirmed (increase-only; logs to activity_logs)
/opt/alt/php83/usr/bin/php artisan erp:set-invoice-start 5246 --confirm
```

- The command only allows **increasing** the counter (it refuses if the requested start is not greater than both the current counter and the highest invoice number already used, including soft-deleted/cancelled orders).
- Numbers are never reused after deletes, cancellations, or restores.

---

## 3b. Voice Note Manual Phone Test Checklist (Android Chrome / Installed PWA)

After deploying, verify microphone recording once on an Android phone:
1. Open **Create Order** → scroll to **Internal Note (Staff Only)** → tap **Record voice note**.
2. **First tap:** Confirm the Android / Chrome system microphone permission prompt appears immediately.
3. **Allow:** Tap **Allow** → confirm recording starts right away with the red dot and running timer (`0:01 / 2:00`), then tap **Stop** and play back the preview.
4. **Deny (optional check):** If microphone permission is denied in Android Settings, confirm the **"How to allow microphone"** guide box appears with **Try again**, while typing a text internal note still works.
5. **Save & Playback:** Save the order, open **Order View**, and confirm the voice note plays cleanly inside the staff-only **Internal Note** card.

---

## 4. Checking `deploy.log` & Deployed Version

- **In the ERP UI (Super Admin):**
  - Open **Notifications** to see `"New version deployed"` (or `"Deploy failed at step ..."` if anything failed).
  - Open **My Profile** (bottom, under *Sign out*) to see the small gray version line, e.g. `Version af153e1 · 21 Dec 2026, 3:10 PM`.
- **In cPanel Terminal or File Manager:**
  - Read `storage/logs/deploy.log` inside your live ERP folder:
    ```bash
    tail -n 50 /home/USERNAME/furniture-erp/storage/logs/deploy.log
    ```

*(Note: If any deploy step fails, `scripts/deploy.sh` automatically runs `php artisan up` so your live ERP never gets stuck in maintenance mode.)*

---

## 4. Rollback Guide (If an Update Causes a Problem)

### A. Code Rollback (Safe, Keeps All New Orders)
1. On your computer, revert the bad commit on `main` and push:
   ```bash
   git checkout main
   git revert HEAD --no-edit
   npm run build
   git add -A && git commit --amend --no-edit
   git push origin main
   ```
2. In **cPanel → Git™ Version Control → Manage → Pull or Deploy**:
   - Click **Update from Remote**
   - Click **Deploy HEAD Commit**
3. Keep `dev` in sync (`git checkout dev && git merge main && git push origin dev`).

### B. Database Restore (Only If Database Data Must Be Rolled Back)
> **Warning:** Restoring a database backup replaces the database with the snapshot taken right before the deploy (any orders created *after* that backup would be overwritten). Only do this if a migration corrupted data.

1. Find the automatic pre-deploy backup in `storage/app/private/backups/` (or on the **Backups** page in the ERP):
   ```bash
   ls -lt /home/USERNAME/furniture-erp/storage/app/private/backups/
   ```
2. Run the built-in restore command in cPanel Terminal (see `docs/RESTORE_GUIDE.md`):
   ```bash
   cd /home/USERNAME/furniture-erp
   php artisan erp:restore storage/app/private/backups/<pre-deploy-db-file>.sql.gz
   ```
   Type `RESTORE` when prompted.


---

## 5. One-Time Live Setup: Real Phone Notifications (Web Push / VAPID)

### Required PHP Extensions (cPanel → Select PHP Version → Extensions)
Make sure these extensions are enabled on PHP 8.3 (all are standard on cPanel):
- `openssl`
- `mbstring`
- `curl`
- `bcmath` (or `gmp` if available)

### Generate & Add VAPID Keys on Live Server (NEVER commit keys to Git)
1. In cPanel Terminal, run:
   ```bash
   cd /home/logeachi/app.rahimaenterprise.com
   /opt/alt/php83/usr/bin/php artisan erp:push-keys
   ```
2. Copy the 3 printed lines into `/home/logeachi/app.rahimaenterprise.com/.env`:
   ```env
   VAPID_PUBLIC_KEY=...
   VAPID_PRIVATE_KEY=...
   VAPID_SUBJECT=mailto:admin@rahimaenterprise.com
   ```
3. Rebuild the config cache:
   ```bash
   /opt/alt/php83/usr/bin/php artisan optimize:clear
   /opt/alt/php83/usr/bin/php artisan optimize
   ```
4. Verify in the ERP: open **Home** → tap **Turn on** on the *"Turn on notifications"* card (or open **My Profile → Phone notifications** → **Turn on** → **Send test in 15 seconds** and lock your phone).
