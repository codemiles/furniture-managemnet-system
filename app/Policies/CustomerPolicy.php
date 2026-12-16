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
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, [
            UserRole::SalesManager,
            UserRole::ShowroomManager,
        ], true);
    }

    public function update(User $user, Customer $customer): bool
    {
        return in_array($user->role, [
            UserRole::SalesManager,
            UserRole::ShowroomManager,
        ], true);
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
