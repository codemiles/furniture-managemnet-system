<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ProductCatalog;
use App\Models\User;

class ProductCatalogPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::SalesManager,
            UserRole::ShowroomManager,
        ], true);
    }

    public function view(User $user, ProductCatalog $product): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, [
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::SalesManager,
            UserRole::ShowroomManager,
        ], true);
    }

    public function update(User $user, ProductCatalog $product): bool
    {
        return $user->isAdminTier();
    }

    public function delete(User $user, ProductCatalog $product): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
