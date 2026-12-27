<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ErpNotification;
use App\Models\User;

class NotificationService
{
    public function notifyRole(
        UserRole $role,
        string $title,
        string $message,
        string $entityType,
        ?int $entityId = null,
        bool $mirrorToSuperAdmin = true,
    ): ErpNotification {
        $notification = ErpNotification::query()->create([
            'recipient_user_id' => null,
            'recipient_role' => $role->value,
            'title' => $title,
            'message' => $message,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'is_read' => false,
        ]);

        $targetRoles = [$role->value];

        if ($mirrorToSuperAdmin && $role !== UserRole::SuperAdmin) {
            $this->mirrorForRole(UserRole::SuperAdmin, $title, $message, $entityType, $entityId);
            $targetRoles[] = UserRole::SuperAdmin->value;
            if ($role !== UserRole::Admin && ! in_array($entityType, ['backup', 'auth', 'security'], true)) {
                $this->mirrorForRole(UserRole::Admin, $title, $message, $entityType, $entityId);
                $targetRoles[] = UserRole::Admin->value;
            }
        }

        $recipientUserIds = User::query()
            ->whereIn('role', array_values(array_unique($targetRoles)))
            ->where('status', UserStatus::Active->value)
            ->pluck('id')
            ->all();

        $this->dispatchWebPush($notification, $recipientUserIds);

        return $notification;
    }

    public function notifyUser(
        User $user,
        string $title,
        string $message,
        string $entityType,
        ?int $entityId = null,
        bool $mirrorToSuperAdmin = true,
    ): ErpNotification {
        $notification = ErpNotification::query()->create([
            'recipient_user_id' => $user->id,
            'recipient_role' => $user->role?->value,
            'title' => $title,
            'message' => $message,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'is_read' => false,
        ]);

        $recipientUserIds = [$user->id];
        $mirrorRoles = [];

        if ($mirrorToSuperAdmin && ! $user->isRole(UserRole::SuperAdmin)) {
            $this->mirrorForRole(UserRole::SuperAdmin, $title, $message, $entityType, $entityId);
            $mirrorRoles[] = UserRole::SuperAdmin->value;
            if (! $user->isRole(UserRole::Admin) && ! in_array($entityType, ['backup', 'auth', 'security'], true)) {
                $this->mirrorForRole(UserRole::Admin, $title, $message, $entityType, $entityId);
                $mirrorRoles[] = UserRole::Admin->value;
            }
        }

        if ($mirrorRoles !== []) {
            $mirroredIds = User::query()
                ->whereIn('role', array_values(array_unique($mirrorRoles)))
                ->where('status', UserStatus::Active->value)
                ->pluck('id')
                ->all();
            $recipientUserIds = array_values(array_unique(array_merge($recipientUserIds, $mirroredIds)));
        }

        $this->dispatchWebPush($notification, $recipientUserIds);

        return $notification;
    }

    /**
     * @param  array<int, int>  $recipientUserIds
     */
    private function dispatchWebPush(ErpNotification $notification, array $recipientUserIds): void
    {
        $push = app(WebPushService::class);
        if (! $push->isConfigured()) {
            return;
        }

        $push->sendToUserIdsAfterResponse(
            $recipientUserIds,
            $push->payloadFromNotification($notification)
        );
    }

    private function mirrorForRole(
        UserRole $role,
        string $title,
        string $message,
        string $entityType,
        ?int $entityId = null,
    ): ErpNotification {
        return ErpNotification::query()->create([
            'recipient_user_id' => null,
            'recipient_role' => $role->value,
            'title' => $title,
            'message' => $message,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'is_read' => false,
        ]);
    }

    public function markEntityReadForUser(User $user, string $entityType, int $entityId): int
    {
        return $this->markEntitiesReadForUser($user, [$entityType], $entityId);
    }

    /**
     * @param  array<int, string>  $entityTypes
     */
    public function markEntitiesReadForUser(User $user, array $entityTypes, int $entityId): int
    {
        return ErpNotification::query()
            ->where('is_read', false)
            ->whereIn('entity_type', $entityTypes)
            ->where('entity_id', $entityId)
            ->where(function ($q) use ($user): void {
                $q->where('recipient_user_id', $user->id)
                    ->orWhere(function ($roleQ) use ($user): void {
                        $roleQ->whereNull('recipient_user_id')
                            ->where('recipient_role', $user->role?->value);
                    });
            })
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
    }

    public function unreadCountForUser(User $user): int
    {
        return (int) once(static function () use ($user): int {
            return ErpNotification::query()
                ->where('is_read', false)
                ->where(function ($q) use ($user): void {
                    $q->where('recipient_user_id', $user->id)
                        ->orWhere(function ($roleQ) use ($user): void {
                            $roleQ->whereNull('recipient_user_id')
                                ->where('recipient_role', $user->role?->value);
                        });
                })
                ->count();
        });
    }
}
