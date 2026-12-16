<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\KhataLog;
use App\Models\User;

class KhataLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isRole(UserRole::FactoryManager) || $user->isAdminTier();
    }

    public function view(User $user, KhataLog $khata): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isRole(UserRole::FactoryManager);
    }

    public function update(User $user, KhataLog $khata): bool
    {
        return $user->isRole(UserRole::FactoryManager) && ! $khata->is_verified_by_admin;
    }

    public function verify(User $user, KhataLog $khata): bool
    {
        return $user->isAdminTier() && ! $khata->is_verified_by_admin;
    }

    public function delete(User $user, KhataLog $khata): bool
    {
        return false;
    }
}
