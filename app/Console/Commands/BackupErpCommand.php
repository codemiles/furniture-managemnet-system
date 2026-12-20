<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BackupErpCommand extends Command
{
    protected $signature = 'erp:backup-local {--type=db : Backup type to create (db, full, csv, or files)}';

    protected $description = 'Create a streaming cPanel-compatible backup (db, full, csv, or files)';

    public function handle(BackupService $backupService): int
    {
        $type = strtolower(trim((string) $this->option('type')));
        if (! in_array($type, ['db', 'full', 'csv', 'files'], true)) {
            $this->error("Invalid backup type [{$type}]. Use --type=db, --type=full, --type=csv, or --type=files.");

            return self::FAILURE;
        }

        $label = match ($type) {
            'full' => 'Full Backup',
            'csv' => 'Orders & Customers CSV',
            'files' => 'Files',
            default => 'Database',
        };

        try {
            $relativePath = match ($type) {
                'full' => $backupService->createFullBackup(),
                'csv' => $backupService->createOrdersCustomersCsvBackup(),
                'files' => $backupService->createFilesBackup(),
                default => $backupService->createDatabaseBackup(),
            };

            $fullPath = Storage::disk('local')->path($relativePath);
            $this->info("{$label} created: {$fullPath}");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $backupService->notifyFailure($label, $e);
            $this->error('Backup failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
