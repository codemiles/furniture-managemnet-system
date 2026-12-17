<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class RestoreErpCommand extends Command
{
    protected $signature = 'erp:restore {file : Backup filename (inside backups/) or full path to .sql.gz/.sql}';

    protected $description = 'Restore the ERP database from a .sql.gz or .sql backup file';

    public function handle(BackupService $backupService): int
    {
        $file = (string) $this->argument('file');

        try {
            $resolvedPath = $backupService->resolveBackupFullPath($file);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! is_file($resolvedPath)) {
            $this->error("Backup file not found: {$resolvedPath}");

            return self::FAILURE;
        }

        $confirmation = $this->ask('WARNING: This will overwrite the database. Type RESTORE to continue');
        if (trim((string) $confirmation) !== 'RESTORE') {
            $this->warn('Restore cancelled.');

            return self::FAILURE;
        }

        $enteredMaintenance = false;

        try {
            if (! app()->isDownForMaintenance()) {
                Artisan::call('down', ['--retry' => 60]);
                $enteredMaintenance = true;
            }

            $this->info("Restoring database from {$resolvedPath}...");
            $statements = $backupService->restoreDatabase($resolvedPath);

            Artisan::call('optimize:clear');
            $this->info("Restore completed ({$statements} SQL statements executed). Caches cleared.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Restore failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            if ($enteredMaintenance && app()->isDownForMaintenance()) {
                Artisan::call('up');
            }
        }
    }
}
