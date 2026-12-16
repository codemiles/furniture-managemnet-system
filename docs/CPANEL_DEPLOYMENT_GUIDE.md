# cPanel Shared Hosting Deployment Guide — Furniture Company ERP

This project is built to run on **standard cPanel shared hosting (PHP 8.2+ & MySQL/MariaDB only)** with **no Node.js server** and **no running queue worker**.

---

## 1. Local Build Before Uploading (One-Time Per Release)
1. Ensure frontend assets are already compiled into `public/build/`:
   ```bash
   npm install
   npm run build
   ```
2. Install production Composer dependencies (or upload the prepared `vendor/` folder if SSH is unavailable):
   ```bash
   composer install --no-dev --optimize-autoloader
   ```

---

## 2. Folder Layout on cPanel (Keep App Outside `public_html`)
Never put `.env`, `app/`, or `storage/` inside `public_html`.

1. Upload the project folder to `/home/<cpanel_user>/furniture-erp/`.
2. Point your domain's **Document Root** in cPanel → **Domains** to `/home/<cpanel_user>/furniture-erp/public`  
   *(OR if using the primary `public_html`, back up `public_html` and replace it with a symlink to `/home/<cpanel_user>/furniture-erp/public`, or move `public/*` into `public_html` and adjust `index.php` paths to `../furniture-erp/...`).*
3. Ensure `storage/` and `bootstrap/cache/` are writable (`775`).

---

## 3. MySQL Database & phpMyAdmin
1. In cPanel → **MySQL Databases**, create a database and user, and grant **ALL PRIVILEGES** (note: `TRIGGER` privilege is included by default on cPanel so the append-only triggers on `activity_logs` and `order_status_history` work).
2. Copy `.env.example` to `.env` inside `/home/<cpanel_user>/furniture-erp/.env` and update:
   ```ini
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://your-domain.com

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=your_cpanel_db
   DB_USERNAME=your_cpanel_user
   DB_PASSWORD=your_cpanel_password

   QUEUE_CONNECTION=sync
   SESSION_DRIVER=database
   CACHE_STORE=database
   SESSION_HTTP_ONLY=true
   SESSION_SAME_SITE=strict
   SESSION_SECURE_COOKIE=true
   ```
3. Run migrations & initial seed (via cPanel **Terminal** / SSH):
   ```bash
   php artisan key:generate --force
   php artisan migrate --force
   php artisan db:seed --class=RoleAndAdminSeeder --force
   php artisan storage:link
   php artisan optimize
   ```
   *(If SSH is unavailable, you can export `furniture_erp` locally from MySQL/phpMyAdmin to a `.sql` file and import it into cPanel phpMyAdmin—remember to enable triggers or import via phpMyAdmin SQL tab.)*

---

## 4. Single Cron Line (Laravel Scheduler)
In cPanel → **Cron Jobs**, add one job running **Once Per Minute (`* * * * *`)**:
```bash
/usr/local/bin/php /home/<cpanel_user>/furniture-erp/artisan schedule:run >> /dev/null 2>&1
```
*(Replace `/usr/local/bin/php` with your cPanel PHP 8.2/8.3 CLI binary path, e.g. `/opt/cpanel/ea-php82/root/usr/bin/php`.)*

---

## 5. First-Time Login After Deployment
- Visit `https://your-domain.com/erp`
- Default seeded Super Admin:
  - Email: `admin@rahimaenterprise.local`
  - Password: `Admin@123456!`
- **Immediately change the Super Admin password** and update `ERP_COMPANY_NAME`, `ERP_COMPANY_ADDRESS`, `ERP_COMPANY_PHONE`, and `ERP_WHATSAPP_NUMBER` in `.env`.
