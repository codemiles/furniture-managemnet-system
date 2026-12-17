<?php

namespace App\Filament\Pages;

use App\Enums\UserRole;
use App\Services\BackupService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class Backups extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-circle-stack';

    protected static ?string $navigationLabel = 'Backups';

    protected static ?string $title = 'Backups';

    protected static ?string $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 15;

    protected static string $view = 'filament.pages.backups';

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

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $service = app(BackupService::class);
        $lastBackupAt = $service->lastSuccessfulDbBackupAt();
        $tz = config('erp.display_timezone', 'Asia/Dhaka');

        $isStaleOrMissing = $lastBackupAt === null || $lastBackupAt->lt(now()->subDays(2));
        $lastBackupText = $lastBackupAt !== null
            ? $lastBackupAt->copy()->timezone($tz)->format('d M Y, h:i A')
            : 'No backup yet';

        return [
            'backups' => $service->listBackups(),
            'lastBackupText' => $lastBackupText,
            'isBackupStale' => $isStaleOrMissing,
            'isBackupPending' => $service->hasRequestedDatabaseBackup(),
        ];
    }
}
