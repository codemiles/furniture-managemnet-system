# cPanel Shared Hosting Deployment Guide — Furniture Company ERP

This project runs on **standard cPanel shared hosting** (PHP + MySQL/MariaDB only) — **no Redis, no Supervisor, no Node.js server, and no root access required**.

---

## 1. PHP Version & Required Extensions
In cPanel → **MultiPHP Manager**, select **PHP 8.2** or **PHP 8.3** (recommended) for your domain/subdomain.  
In cPanel → **Select PHP Version → Extensions**, enable these extensions:
- `pdo_mysql`
- `gd` *(with WebP support enabled)*
- `zip`
- `bcmath`
- `intl`
- `fileinfo`
- `mbstring`
- `openssl`
- `exif`
- `curl`

In cPanel → **Select PHP Version → Options** (or **MultiPHP INI Editor**), set these PHP limits for mobile phone photo uploads and PDF generation:
- `upload_max_filesize = 16M`
- `post_max_size = 20M`
- `memory_limit = 256M`
- `max_execution_time = 120`

---

## 2. Local Build Before Uploading (Once Per Release)
1. Compile minified frontend assets into `public/build/`:
   ```bash
   npm install
   npm run build
   ```
2. Install production Composer dependencies (on cPanel via Terminal if available, OR locally and upload `vendor/` excluding dev packages; exclude dev files listed in `.deployignore`):
   ```bash
   composer install --no-dev --optimize-autoloader --classmap-authoritative
   ```

---

## 3. Folder Layout on cPanel (Keep App Outside `public_html`)
Never put `.env`, `app/`, `database/`, `vendor/`, or `storage/` inside `public_html`.

1. Upload the project folder to `/home/<cpanel_user>/furniture-erp/`.
2. In cPanel → **Domains**, point your domain/subdomain **Document Root** directly to:
   `/home/<cpanel_user>/furniture-erp/public`  
   *(If using primary `public_html`, replace `public_html` with a symlink to `/home/<cpanel_user>/furniture-erp/public`, or move `public/*` into `public_html` and update `index.php` paths to `../furniture-erp/...`.)*
3. Ensure `storage/` and `bootstrap/cache/` are writable (`775`).
4. Note on `public/storage`: `php artisan storage:link` creates the symlink for faster static serving. If symlinks are disabled on your host, the built-in `/storage/{path}` PHP fallback route automatically serves public avatar and catalog images safely.

---

## 4. Production `.env` & Database Setup (No Redis)
1. In cPanel → **MySQL® Databases**, create a database + user and grant **ALL PRIVILEGES** (`TRIGGER` privilege is required for append-only audit logs and is included by default on cPanel).
2. Copy `.env.example` to `/home/<cpanel_user>/furniture-erp/.env` and set your real values (`.env.example` already uses cPanel-safe defaults with no Redis):
   ```ini
   APP_NAME="Rahima Enterprise ERP"
   APP_ENV=production
   APP_KEY=
   APP_DEBUG=false
   APP_URL=https://erp.your-domain.com

   ERP_COMPANY_NAME="Rahima Enterprise"
   ERP_COMPANY_ADDRESS="Showroom Address, Dhaka, Bangladesh"
   ERP_COMPANY_PHONE="017XXXXXXXX"
   ERP_WHATSAPP_NUMBER="88017XXXXXXXX"
   ERP_DISPLAY_TIMEZONE="Asia/Dhaka"

   LOG_CHANNEL=daily
   LOG_DAILY_DAYS=14
   LOG_LEVEL=error

   DEBUGBAR_ENABLED=false
   TELESCOPE_ENABLED=false

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=your_cpanel_db
   DB_USERNAME=your_cpanel_user
   DB_PASSWORD=your_cpanel_password

   SESSION_DRIVER=database
   SESSION_LIFETIME=60
   SESSION_ENCRYPT=true
   SESSION_HTTP_ONLY=true
   SESSION_SAME_SITE=strict
   SESSION_SECURE_COOKIE=true

   QUEUE_CONNECTION=sync
   CACHE_STORE=database
   ```

---

## 5. First-Time Install Commands (cPanel Terminal / SSH)
```bash
cd /home/<cpanel_user>/furniture-erp
php artisan key:generate --force
php artisan migrate --force
php artisan db:seed --class=RoleAndAdminSeeder --force
php artisan erp:create-admin
php artisan storage:link
php artisan optimize
php artisan filament:optimize
php artisan icons:cache
php artisan erp:check-server
```
- `RoleAndAdminSeeder` only creates roles and ID sequences in production (no demo users, orders, or default passwords).
- `php artisan erp:create-admin` creates your first `super_admin` interactively with a strong password.
- `php artisan erp:check-server` checks PHP version, extensions, GD WebP, ZipArchive encryption, folder permissions, DB connection, storage link, and scheduler status.

---

## 6. Single Cron Line (Daily Backup + Weekly Files + Scheduler)
1. Find your PHP 8.2/8.3 CLI binary path in cPanel Terminal:
   ```bash
   which php
   ls /opt/cpanel/ea-php8*/root/usr/bin/php
   ```
2. In cPanel → **Cron Jobs**, add **Once Per Minute (`* * * * *`)**:
   ```cron
   * * * * * /opt/cpanel/ea-php83/root/usr/bin/php /home/<cpanel_user>/furniture-erp/artisan schedule:run >> /dev/null 2>&1
   ```
   *(Replace the PHP path with `ea-php82` or your `which php` output if PHP 8.2 is used.)*

---

## 7. After Every Update
Run these commands after pulling or uploading updated code:
```bash
php artisan migrate --force
php artisan optimize:clear
php artisan optimize
php artisan filament:optimize
php artisan icons:cache
```
