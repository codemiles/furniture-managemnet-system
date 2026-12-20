<?php

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Services\BackupService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use RuntimeException;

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

    public function markDownloadStarted(string $filename, BackupService $backupService): void
    {
        abort_unless(self::canAccess(), 403);

        if (! BackupService::isValidBackupFilename($filename)) {
            return;
        }

        if ($backupService->isLatestDatabaseBackup($filename)) {
            $this->downloadedPromptFilename = null;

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

    public function requestDeleteBackup(string $filename, BackupService $backupService): void
    {
        abort_unless(self::canAccess(), 403);

        if ($backupService->isLatestDatabaseBackup($filename)) {
            Notification::make()
                ->title('Cannot delete latest database backup')
                ->body('The latest database backup is always kept on the server for safety.')
                ->danger()
                ->send();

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
            'isBackupPending' => $service->hasRequestedDatabaseBackup(),
            'spaceInfo' => $service->storageSpaceSummary($backups),
            'showWeeklyDownloadReminder' => $service->shouldRemindWeeklyFilesDownload($backups),
            'dbRetention' => $service->dbRetentionCount(),
            'filesRetention' => $service->filesRetentionCount(),
        ];
    }
}
