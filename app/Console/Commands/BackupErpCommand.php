<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BackupErpCommand extends Command
{
    protected $signature = 'erp:backup-local {--type=db : Backup type to create (db or files)}';

    protected $description = 'Create a streaming cPanel-compatible database (.sql.gz) or files (.zip) backup';

    public function handle(BackupService $backupService): int
    {
        $type = strtolower(trim((string) $this->option('type')));
        if (! in_array($type, ['db', 'files'], true)) {
            $this->error("Invalid backup type [{$type}]. Use --type=db or --type=files.");

            return self::FAILURE;
        }

        try {
            $relativePath = $type === 'files'
                ? $backupService->createFilesBackup()
                : $backupService->createDatabaseBackup();

            $fullPath = Storage::disk('local')->path($relativePath);
            $this->info(ucfirst($type)." backup created: {$fullPath}");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $backupService->notifyFailure($type === 'files' ? 'Files' : 'Database', $e);
            $this->error('Backup failed: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
