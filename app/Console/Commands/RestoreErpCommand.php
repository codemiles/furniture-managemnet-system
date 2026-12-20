<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class RestoreErpCommand extends Command
{
    protected $signature = 'erp:restore
        {file : Backup filename (inside backups/) or full path to full-backup-*.zip or .sql.gz/.sql}
        {--min-invoice= : Minimum invoice sequence number to preserve after restore}';

    protected $description = 'Restore the ERP from a downloaded Full Backup (.zip) or database dump (.sql.gz/.sql)';

    public function handle(BackupService $backupService): int
    {
        $file = (string) $this->argument('file');
        $minInvoiceOption = $this->option('min-invoice');
        $minInvoice = ($minInvoiceOption !== null && $minInvoiceOption !== '') ? max(0, (int) $minInvoiceOption) : null;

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

        $isFullZip = str_ends_with(strtolower($resolvedPath), '.zip');
        $backupDateLabel = date('d M Y, h:i A', (int) @filemtime($resolvedPath));

        if ($isFullZip) {
            try {
                $manifest = $backupService->readFullBackupManifest($resolvedPath);
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            if (! empty($manifest['created_at_dhaka'])) {
                $backupDateLabel = (string) $manifest['created_at_dhaka'];
            } elseif (! empty($manifest['created_at'])) {
                $backupDateLabel = (string) $manifest['created_at'];
            }

            $this->info("Full Backup Date: {$backupDateLabel}");
            if (! empty($manifest['counts']) && is_array($manifest['counts'])) {
                $this->line('Table row counts in backup:');
                foreach ($manifest['counts'] as $table => $count) {
                    $this->line("  - {$table}: {$count}");
                }
            }
            $this->warn("Everything after {$backupDateLabel} will be replaced.");
        } else {
            $this->warn("Everything after {$backupDateLabel} will be replaced.");
        }

        $confirmation = $this->ask('WARNING: This will overwrite the database. Type RESTORE to continue');
        if (trim((string) $confirmation) !== 'RESTORE') {
            $this->warn('Restore cancelled.');

            return self::FAILURE;
        }

        $enteredMaintenance = false;

        try {
            // Take a safety database backup of the current state first (if tables exist)
            try {
                $safetyPath = $backupService->createSafetyDatabaseBackup();
                $this->info("Safety pre-restore backup saved: {$safetyPath}");
            } catch (Throwable $safetyErr) {
                $this->warn('Skipping pre-restore safety backup (database may be empty): '.$safetyErr->getMessage());
            }

            if (! app()->isDownForMaintenance()) {
                Artisan::call('down', ['--retry' => 60]);
                $enteredMaintenance = true;
            }

            if ($isFullZip) {
                $this->info("Restoring full backup (database + files) from {$resolvedPath}...");
                $result = $backupService->restoreFullBackup($resolvedPath);
                $statements = $result['statements'];
                $filesRestored = $result['files_restored'];

                $seqs = $backupService->syncSequencesAfterRestore($minInvoice);

                try {
                    Artisan::call('storage:link');
                } catch (Throwable) {
                    // Symlink may already exist or be disabled on cPanel (fallback route handles /storage)
                }

                Artisan::call('optimize:clear');
                $this->info("Full restore completed ({$statements} SQL statements, {$filesRestored} files restored). Sequences synced (invoice_no >= {$seqs['invoice_no']}, customer_code >= {$seqs['customer_code']}). Caches cleared.");
            } else {
                $this->info("Restoring database from {$resolvedPath}...");
                $statements = $backupService->restoreDatabase($resolvedPath);

                $seqs = $backupService->syncSequencesAfterRestore($minInvoice);

                Artisan::call('optimize:clear');
                $this->info("Restore completed ({$statements} SQL statements executed). Sequences synced (invoice_no >= {$seqs['invoice_no']}, customer_code >= {$seqs['customer_code']}). Caches cleared.");
            }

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
