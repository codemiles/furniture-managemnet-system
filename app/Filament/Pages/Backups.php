<?php

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Services\BackupService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use RuntimeException;
use Throwable;

class Backups extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?string $navigationLabel = 'Backups';

    protected static ?string $title = 'Backups';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 15;

    protected static string $view = 'filament.pages.backups';

    public ?string $downloadedPromptFilename = null;

    public ?string $confirmDeleteFilename = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isRole(UserRole::SuperAdmin) === true;
    }

    public function requestFullBackup(BackupService $backupService): void
    {
        abort_unless(self::canAccess(), 403);

        $backupService->requestFullBackup();

        Notification::make()
            ->title('Preparing Full Backup… ready in 1–2 minutes')
            ->body('The scheduler will package the database, uploaded files, and manifest.json in the background. Refresh shortly to download it.')
            ->success()
            ->send();
    }

    public function exportOrdersCustomersCsv(BackupService $backupService): void
    {
        abort_unless(self::canAccess(), 403);

        try {
            $relativePath = $backupService->createOrdersCustomersCsvBackup();
            $filename = basename($relativePath);

            Notification::make()
                ->title('Orders & Customers CSV ready')
                ->body("Created {$filename} (UTF-8 Excel CSV for viewing/safekeeping, not for restore). Click Download below.")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Could not create CSV export')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function backupNow(BackupService $backupService): void
    {
        abort_unless(self::canAccess(), 403);

        $backupService->requestDatabaseBackup();

        Notification::make()
            ->title('Backup started, it will be ready in 1–2 minutes')
            ->body('The scheduler will generate the database backup in the background. Refresh this page shortly.')
            ->success()
            ->send();
    }

    public function markDownloadStarted(string $filename): void
    {
        abort_unless(self::canAccess(), 403);

        if (! BackupService::isValidBackupFilename($filename)) {
            return;
        }

        $this->confirmDeleteFilename = null;
        $this->downloadedPromptFilename = $filename;
    }

    public function keepDownloadedBackup(): void
    {
        abort_unless(self::canAccess(), 403);

        $this->downloadedPromptFilename = null;
    }

    public function requestDeleteBackup(string $filename): void
    {
        abort_unless(self::canAccess(), 403);

        if (! BackupService::isValidBackupFilename($filename)) {
            return;
        }

        $this->downloadedPromptFilename = null;
        $this->confirmDeleteFilename = $filename;
    }

    public function cancelDeleteBackup(): void
    {
        abort_unless(self::canAccess(), 403);

        $this->confirmDeleteFilename = null;
    }

    public function confirmDeleteBackup(?string $filename = null, ?BackupService $backupService = null): void
    {
        abort_unless(self::canAccess(), 403);

        $target = $filename ?: $this->confirmDeleteFilename ?: $this->downloadedPromptFilename;
        if (! $target) {
            return;
        }

        $service = $backupService ?? app(BackupService::class);

        try {
            $service->deleteBackup($target, auth()->user());

            $this->downloadedPromptFilename = null;
            $this->confirmDeleteFilename = null;

            Notification::make()
                ->title('Backup deleted from server')
                ->body("Removed {$target} to free up server space.")
                ->success()
                ->send();
        } catch (RuntimeException $e) {
            $this->downloadedPromptFilename = null;
            $this->confirmDeleteFilename = null;

            Notification::make()
                ->title('Could not delete backup')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $service = app(BackupService::class);
        $backups = $service->listBackups();
        $lastBackupAt = $service->lastSuccessfulDbBackupAt();
        $tz = config('erp.display_timezone', 'Asia/Dhaka');

        $isStaleOrMissing = $lastBackupAt === null || $lastBackupAt->lt(now()->subDays(2));
        $lastBackupText = $lastBackupAt !== null
            ? $lastBackupAt->copy()->timezone($tz)->format('d M Y, h:i A')
            : 'No backup yet';

        return [
            'backups' => $backups,
            'lastBackupText' => $lastBackupText,
            'isBackupStale' => $isStaleOrMissing,
            'isFullBackupPending' => $service->hasRequestedFullBackup(),
            'isBackupPending' => $service->hasRequestedDatabaseBackup(),
            'spaceInfo' => $service->storageSpaceSummary($backups),
            'showFullBackupReminder' => $service->shouldRemindFullBackupDownload(),
            'dbRetention' => $service->dbRetentionCount(),
        ];
    }
}
