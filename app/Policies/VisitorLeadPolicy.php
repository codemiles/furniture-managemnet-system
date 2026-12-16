<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\VisitorLead;

class VisitorLeadPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isRole(UserRole::ShowroomManager) || $user->isAdminTier();
    }

    public function view(User $user, VisitorLead $lead): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isRole(UserRole::ShowroomManager);
    }

    public function update(User $user, VisitorLead $lead): bool
    {
        return $user->isRole(UserRole::ShowroomManager);
    }

    public function delete(User $user, VisitorLead $lead): bool
    {
        return false;
    }
}
