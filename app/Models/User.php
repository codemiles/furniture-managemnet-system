<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasAvatar
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'password',
        'role',
        'designation',
        'avatar_url',
        'failed_login_attempts',
        'first_failed_login_at',
        'locked_until',
        'status',
        'must_change_password',
        'password_changed_at',
        'last_login_at',
        'notification_sound_enabled',
        'notification_vibrate_enabled',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'status' => UserStatus::class,
            'failed_login_attempts' => 'integer',
            'first_failed_login_at' => 'datetime',
            'locked_until' => 'datetime',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'notification_sound_enabled' => 'boolean',
            'notification_vibrate_enabled' => 'boolean',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isActive();
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatar_url ? '/storage/'.ltrim($this->avatar_url, '/') : null;
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function isRole(UserRole $role): bool
    {
        return $this->role === $role || $this->hasRole($role->value);
    }

    public function isAdminTier(): bool
    {
        return $this->isRole(UserRole::SuperAdmin) || $this->isRole(UserRole::Admin);
    }
}
