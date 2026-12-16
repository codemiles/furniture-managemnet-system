<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ProductCategory;
use App\Models\User;

class ProductCategoryPolicy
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

    public function view(User $user, ProductCategory $category): bool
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

    public function update(User $user, ProductCategory $category): bool
    {
        return $user->isAdminTier();
    }

    public function delete(User $user, ProductCategory $category): bool
    {
        return false;
    }
}
