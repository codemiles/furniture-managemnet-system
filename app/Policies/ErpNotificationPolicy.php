<?php

namespace App\Policies;

use App\Models\ErpNotification;
use App\Models\User;

class ErpNotificationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ErpNotification $notification): bool
    {
        return $notification->recipient_user_id === $user->id
            || ($notification->recipient_user_id === null && $notification->recipient_role === $user->role?->value);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ErpNotification $notification): bool
    {
        return $this->view($user, $notification);
    }

    public function delete(User $user, ErpNotification $notification): bool
    {
        return false;
    }
}
