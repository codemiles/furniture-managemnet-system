<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\RawMaterial;
use App\Models\User;

class RawMaterialPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isRole(UserRole::FactoryManager) || $user->isAdminTier();
    }

    public function view(User $user, RawMaterial $material): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isRole(UserRole::FactoryManager);
    }

    public function update(User $user, RawMaterial $material): bool
    {
        return $user->isRole(UserRole::FactoryManager);
    }

    public function delete(User $user, RawMaterial $material): bool
    {
        return false;
    }
}
