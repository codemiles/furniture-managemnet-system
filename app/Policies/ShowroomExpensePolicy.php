<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ShowroomExpense;
use App\Models\User;

class ShowroomExpensePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isRole(UserRole::ShowroomManager) || $user->isAdminTier();
    }

    public function view(User $user, ShowroomExpense $expense): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isRole(UserRole::ShowroomManager);
    }

    public function update(User $user, ShowroomExpense $expense): bool
    {
        return false;
    }

    public function delete(User $user, ShowroomExpense $expense): bool
    {
        return false;
    }
}
