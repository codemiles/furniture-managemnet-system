<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\User;

class CustomerPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [
            UserRole::SalesManager,
            UserRole::ShowroomManager,
            UserRole::Admin,
            UserRole::SuperAdmin,
        ], true);
    }

    public function view(User $user, Customer $customer): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        if ($user->isRole(UserRole::SalesManager)) {
            return (int) $customer->created_by_id === (int) $user->id
                || $customer->orders()->where('sales_manager_id', $user->id)->exists();
        }

        return true;
    }

    public function create(User $user): bool
    {
        return in_array($user->role, [
            UserRole::SalesManager,
            UserRole::ShowroomManager,
            UserRole::Admin,
            UserRole::SuperAdmin,
        ], true);
    }

    public function update(User $user, Customer $customer): bool
    {
        if ($user->isRole(UserRole::SalesManager)) {
            return (int) $customer->created_by_id === (int) $user->id
                || $customer->orders()->where('sales_manager_id', $user->id)->exists();
        }

        return in_array($user->role, [UserRole::ShowroomManager, UserRole::SuperAdmin], true);
    }

    public function delete(User $user, Customer $customer): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
