# Database & Full Backup Restore Guide — Rahima Enterprise ERP

Backups are stored in `storage/app/private/backups/` (outside `public_html` so nobody on the internet can download them):
- **Automatic Nightly Database Backup (02:00 AM Asia/Dhaka):** `db-YYYY-MM-DD_His.sql.gz` — only the **latest 1** stays on the server (the new one replaces the old one).
- **Manual Full Backup (from ERP → Backups):** `full-backup-YYYY-MM-DD_HHmm.zip` — contains `database.sql.gz` + `private/` (invoices, attachments, khata) + `public/` (avatars, catalog thumbnails) + `manifest.json`. Download it to your computer and delete it from the server to save hosting space.
- **Orders & Customers CSV (from ERP → Backups):** `orders-customers-YYYY-MM-DD_HHmm.zip` — Excel-ready UTF-8 CSVs with Bangla support. **For viewing/safekeeping only — NOT for restore.**

---

## Option A: Restore from a Downloaded Full Backup Zip (Recommended)

1. Open **cPanel → File Manager** and navigate to:
   `/home/YOUR_CPANEL_USER/furniture-erp/storage/app/private/backups/`
2. Click **Upload** and upload your downloaded `full-backup-YYYY-MM-DD_HHmm.zip` file.
3. Open **cPanel → Terminal** (or SSH into your server) and enter your project folder:
   ```bash
   cd /home/YOUR_CPANEL_USER/furniture-erp
   ```
4. Run the restore command:
   ```bash
   php artisan erp:restore full-backup-2026-12-20_1500.zip
   ```
   *(Optional: if invoices were created after this backup and you want to guarantee invoice numbering continues above a specific number, pass `--min-invoice=500`.)*
5. The command will display the backup date and table row counts from `manifest.json`, show a warning (`Everything after <date> will be replaced`), and ask you to type **`RESTORE`**.
6. After typing `RESTORE`, the command automatically:
   - Saves a safety pre-restore backup of the current database (`safety-pre-restore-*.sql.gz`)
   - Turns on maintenance mode (`php artisan down`)
   - Imports `database.sql.gz` statement by statement
   - Restores `private/` and `public/` uploaded files
   - Advances `invoice_no` and `customer_code` sequences so old numbers are never reused
   - Runs `storage:link` and `optimize:clear`
   - Brings the site back online (`php artisan up`)
7. Once verified, you can delete the uploaded zip (and safety backup) from **ERP → Backups** to free hosting space.

*(You can also run `php artisan erp:restore db-2026-12-20_020000.sql.gz` to restore a database-only dump.)*

---

## Option B: Database Restore via cPanel phpMyAdmin (No Terminal Needed)

If you do not have SSH/Terminal access:

### 1. Restore the Database (phpMyAdmin)
1. Unzip your downloaded `full-backup-YYYY-MM-DD_HHmm.zip` on your computer — inside you will find `database.sql.gz` (or use a `db-*.sql.gz` file directly).
2. Open **cPanel → phpMyAdmin** and select your ERP database on the left sidebar.
3. Select all tables → **With selected: Drop** → confirm.
4. Click the **Import** tab → **Choose File** → select `database.sql.gz` (phpMyAdmin unzips `.sql.gz` automatically) → click **Import** / **Go**.
5. Wait for the green **Import has been successfully finished** banner.

### 2. Restore Uploaded Photos & PDFs (cPanel File Manager)
1. Open **cPanel → File Manager** and go to `/home/YOUR_CPANEL_USER/furniture-erp/storage/app/`.
2. Upload your `full-backup-YYYY-MM-DD_HHmm.zip` into a temporary folder, extract it, and copy the `private/` and `public/` folders into `/home/YOUR_CPANEL_USER/furniture-erp/storage/app/` (do not overwrite `storage/app/private/backups/`).
3. Delete the temporary folder and zip file afterward to free hosting space.
