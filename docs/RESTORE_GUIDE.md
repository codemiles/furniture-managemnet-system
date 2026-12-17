# Database & Files Restore Guide — Rahima Enterprise ERP

This ERP saves backups in `storage/app/private/backups/` (outside `public_html` so nobody on the internet can download them):
- **Database backups (daily, 02:00 Asia/Dhaka):** `db-YYYY-MM-DD_His.sql.gz` (last 7 kept)
- **Uploaded files backup (weekly, Friday 03:00 Asia/Dhaka):** `files-YYYY-MM-DD_His.zip` (latest 1 kept)

You can also download any backup anytime from **ERP → Backups** (Super Admin only).

---

## Option A: Restore via Artisan Command (Recommended if you have cPanel Terminal / SSH)

1. Open **cPanel → Terminal** (or SSH into your server) and enter your project folder:
   ```bash
   cd /home/YOUR_CPANEL_USER/furniture-erp
   ```
2. Find the database backup filename you want to restore:
   ```bash
   ls -lh storage/app/private/backups/
   ```
3. Run the restore command with the filename (or full file path):
   ```bash
   php artisan erp:restore db-2026-12-17_020000.sql.gz
   ```
4. When prompted, type **`RESTORE`** and press Enter.
   - The app automatically enables maintenance mode (`php artisan down`), imports the `.sql.gz` statement by statement, clears caches, and brings the site back online (`php artisan up`).
5. **If you also need to restore uploaded photos/PDFs:** unzip the latest `files-*.zip` into `storage/app/`:
   ```bash
   unzip -o storage/app/private/backups/files-2026-12-18_030000.zip -d storage/app/
   ```
   *(Verify `php artisan storage:link` points `public/storage` to `storage/app/public`.)*

---

## Option B: Restore via cPanel phpMyAdmin + File Manager (No Terminal Needed)

### 1. Restore the Database (phpMyAdmin)
1. Download the `db-*.sql.gz` file from **ERP → Backups** (or from `storage/app/private/backups/` in cPanel File Manager).
2. Open **cPanel → phpMyAdmin** and select your ERP database on the left sidebar.
3. First check all tables on the right side, choose **With selected: Drop**, and confirm *(Note: phpMyAdmin can import `.sql.gz` directly because the dump already includes `DROP TABLE IF EXISTS`, `DROP TRIGGER IF EXISTS`, and `SET FOREIGN_KEY_CHECKS = 0`)*.
4. Click the **Import** tab at the top.
5. Click **Choose File**, select your `db-YYYY-MM-DD_His.sql.gz` file directly (phpMyAdmin unzips `.sql.gz` automatically), leave format as **SQL**, and click **Import** / **Go**.
6. Wait for the green **Import has been successfully finished** banner.

### 2. Restore Uploaded Photos & PDFs (cPanel File Manager)
1. Open **cPanel → File Manager** and navigate to `/home/YOUR_CPANEL_USER/furniture-erp/storage/app/`.
2. Click **Upload** (or copy from `storage/app/private/backups/`) and select your `files-YYYY-MM-DD_His.zip` archive.
3. Right-click `files-YYYY-MM-DD_His.zip` → **Extract** → extract directly into `/home/YOUR_CPANEL_USER/furniture-erp/storage/app/`.
   - It restores `private/` (order attachments, invoices, khata photos) and `public/` (avatars, catalog thumbnails) right into their exact folders.
4. Delete the temporary `files-*.zip` copy from `storage/app/` after extracting so you don't waste disk space.
