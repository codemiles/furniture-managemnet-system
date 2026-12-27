<?php

namespace App\Enums;

enum UserRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case ShowroomManager = 'showroom_manager';
    case SalesManager = 'sales_manager';
    case FactoryManager = 'factory_manager';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::Admin => 'Admin',
            self::ShowroomManager => 'Showroom Manager',
            self::SalesManager => 'Sales Manager',
            self::FactoryManager => 'Factory Manager',
        };
    }

    public function isAdminTier(): bool
    {
        return in_array($this, [self::SuperAdmin, self::Admin], true);
    }

    public function idleTimeoutMinutes(): int
    {
        return (int) config("erp.security.idle_timeout_minutes.{$this->value}", 43200);
    }

    public function minPasswordLength(): int
    {
        return $this === self::SuperAdmin
            ? (int) config('erp.security.super_admin_password_min_length', 8)
            : (int) config('erp.security.staff_password_min_length', 8);
    }
}
