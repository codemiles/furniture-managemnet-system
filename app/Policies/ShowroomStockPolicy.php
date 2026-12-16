<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ShowroomStock;
use App\Models\User;

class ShowroomStockPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [
            UserRole::ShowroomManager,
            UserRole::SalesManager,
            UserRole::Admin,
            UserRole::SuperAdmin,
        ], true);
    }

    public function view(User $user, ShowroomStock $stock): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isRole(UserRole::ShowroomManager);
    }

    public function update(User $user, ShowroomStock $stock): bool
    {
        return $user->isRole(UserRole::ShowroomManager);
    }

    public function delete(User $user, ShowroomStock $stock): bool
    {
        return false;
    }
}
