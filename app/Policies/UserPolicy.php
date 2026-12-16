<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isRole(UserRole::SuperAdmin);
    }

    public function view(User $user, User $model): bool
    {
        return $user->isRole(UserRole::SuperAdmin);
    }

    public function create(User $user): bool
    {
        return $user->isRole(UserRole::SuperAdmin);
    }

    public function update(User $user, User $model): bool
    {
        return $user->isRole(UserRole::SuperAdmin);
    }

    public function delete(User $user, User $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
