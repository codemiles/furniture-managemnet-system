<?php

namespace App\Jobs;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendOrderNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly ?string $roleValue,
        public readonly ?int $userId,
        public readonly string $title,
        public readonly string $message,
        public readonly string $entityType,
        public readonly ?int $entityId = null,
        public readonly bool $mirrorToSuperAdmin = true,
    ) {}

    public function handle(NotificationService $notificationService): void
    {
        if ($this->userId !== null) {
            $user = User::query()->find($this->userId);
            if ($user) {
                $notificationService->notifyUser(
                    $user,
                    $this->title,
                    $this->message,
                    $this->entityType,
                    $this->entityId,
                    $this->mirrorToSuperAdmin
                );
            }

            return;
        }

        if ($this->roleValue !== null) {
            $role = UserRole::tryFrom($this->roleValue);
            if ($role) {
                $notificationService->notifyRole(
                    $role,
                    $this->title,
                    $this->message,
                    $this->entityType,
                    $this->entityId,
                    $this->mirrorToSuperAdmin
                );
            }
        }
    }
}
