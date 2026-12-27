<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\FactoryReadyStock;
use App\Models\User;

class FactoryReadyStockPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [
            UserRole::FactoryManager,
            UserRole::ShowroomManager,
            UserRole::SalesManager,
            UserRole::Admin,
            UserRole::SuperAdmin,
        ], true);
    }

    public function view(User $user, FactoryReadyStock $stock): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isRole(UserRole::FactoryManager);
    }

    public function update(User $user, FactoryReadyStock $stock): bool
    {
        return $user->isRole(UserRole::FactoryManager);
    }

    public function delete(User $user, FactoryReadyStock $stock): bool
    {
        return false;
    }
}
