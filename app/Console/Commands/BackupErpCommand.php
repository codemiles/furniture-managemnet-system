<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class BackupErpCommand extends Command
{
    protected $signature = 'erp:backup-local';

    protected $description = 'Create a daily cPanel-compatible JSON database & uploaded files backup archive';

    public function handle(): int
    {
        $timestamp = now()->format('Y-m-d_His');
        $backupDir = 'backups';
        Storage::disk('local')->makeDirectory($backupDir);

        $zipFullPath = Storage::disk('local')->path("{$backupDir}/erp-backup-{$timestamp}.zip");
        $zip = new ZipArchive;

        if ($zip->open($zipFullPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->error("Could not create backup archive at {$zipFullPath}");

            return self::FAILURE;
        }

        // 1. Export all application tables cleanly as JSON (works identically across MySQL/MariaDB on cPanel without shell exec!)
        $tables = [
            'users', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions',
            'customers', 'product_categories', 'products_catalog', 'showroom_stock', 'raw_materials',
            'stock_movements', 'khata_logs', 'orders', 'order_items', 'order_attachments',
            'order_status_history', 'order_revisions', 'order_change_requests',
            'payment_transactions', 'delivery_records', 'servicing_tickets',
            'showroom_expenses', 'visitor_leads', 'notifications', 'activity_logs',
            'id_sequences',
        ];

        $dump = ['exported_at_utc' => now()->toIso8601String(), 'tables' => []];
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                $dump['tables'][$table] = DB::table($table)->get()->all();
            }
        }

        $zip->addFromString('database-snapshot.json', json_encode($dump, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // 2. Include uploaded private & public files (invoices, reference designs, photos, avatars, thumbnails)
        foreach (['order-attachments', 'invoices', 'khata-photos'] as $folder) {
            foreach (Storage::disk('local')->allFiles($folder) as $file) {
                $zip->addFile(Storage::disk('local')->path($file), "private/{$file}");
            }
        }

        foreach (['avatars', 'catalog-thumbnails'] as $publicFolder) {
            foreach (Storage::disk('public')->allFiles($publicFolder) as $file) {
                $zip->addFile(Storage::disk('public')->path($file), "public/{$file}");
            }
        }

        $zip->close();

        // Retain last 14 backups
        $files = collect(Storage::disk('local')->files($backupDir))
            ->sortDesc()
            ->values();

        foreach ($files->slice(14) as $oldFile) {
            Storage::disk('local')->delete($oldFile);
        }

        $this->info("Backup created: {$zipFullPath}");

        return self::SUCCESS;
    }
}
