<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\SessionRevocationService;
use App\Support\ErpDate;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected static string $view = 'filament.resources.user-resource.pages.list-users';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $roleFilter = '';

    #[Url(except: '')]
    public string $statusFilter = '';

    public ?int $confirmToggleUserId = null;

    public string $confirmToggleUserName = '';

    public bool $confirmToggleWillDeactivate = false;

    public function getTitle(): string
    {
        return 'Users';
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setRoleFilter(string $role): void
    {
        $this->roleFilter = $role;
        $this->resetPage();
    }

    public function setStatusFilter(string $status): void
    {
        $this->statusFilter = $status;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->roleFilter = '';
        $this->statusFilter = '';
        $this->resetPage();
    }

    public function getCreateUrl(): string
    {
        return UserResource::getUrl('create');
    }

    public function getEditUrl(User $user): string
    {
        return UserResource::getUrl('edit', ['record' => $user]);
    }

    public function promptToggleStatus(int $userId): void
    {
        abort_unless(auth()->user()?->isRole(UserRole::SuperAdmin), 403);

        $target = User::query()->findOrFail($userId);

        if ($target->id === auth()->id()) {
            Notification::make()->title('You cannot deactivate your own account.')->danger()->send();

            return;
        }

        if ($target->isActive() && $this->isLastActiveSuperAdmin($target)) {
            Notification::make()
                ->title('Cannot deactivate last Super Admin')
                ->body('At least one active Super Admin must remain.')
                ->danger()
                ->send();

            return;
        }

        $this->confirmToggleUserId = $target->id;
        $this->confirmToggleUserName = (string) $target->name;
        $this->confirmToggleWillDeactivate = $target->isActive();
    }

    public function cancelToggleStatus(): void
    {
        $this->confirmToggleUserId = null;
        $this->confirmToggleUserName = '';
        $this->confirmToggleWillDeactivate = false;
    }

    public function confirmToggleStatus(): void
    {
        abort_unless(auth()->user()?->isRole(UserRole::SuperAdmin), 403);

        if (! $this->confirmToggleUserId) {
            return;
        }

        $target = User::query()->findOrFail($this->confirmToggleUserId);

        if ($target->id === auth()->id()) {
            $this->cancelToggleStatus();
            Notification::make()->title('You cannot deactivate your own account.')->danger()->send();

            return;
        }

        $newStatus = $target->isActive() ? UserStatus::Inactive : UserStatus::Active;

        if ($newStatus === UserStatus::Inactive && $this->isLastActiveSuperAdmin($target)) {
            $this->cancelToggleStatus();
            Notification::make()
                ->title('Cannot deactivate last Super Admin')
                ->body('At least one active Super Admin must remain.')
                ->danger()
                ->send();

            return;
        }

        $target->update(['status' => $newStatus]);

        if ($newStatus === UserStatus::Inactive) {
            app(SessionRevocationService::class)->revokeAllForUser($target);
        }

        app(ActivityLogger::class)->log(
            'USER_STATUS_CHANGED',
            "Changed status of [{$target->email}] to {$newStatus->value}.",
            auth()->user(),
            'user',
            $target->id
        );

        $this->cancelToggleStatus();

        Notification::make()
            ->title($newStatus === UserStatus::Inactive ? "{$target->name} deactivated and signed out." : "{$target->name} activated.")
            ->success()
            ->send();
    }

    public function isLastActiveSuperAdmin(User $user): bool
    {
        if ($user->role !== UserRole::SuperAdmin || $user->status !== UserStatus::Active) {
            return false;
        }

        return User::query()
            ->where('role', UserRole::SuperAdmin->value)
            ->where('status', UserStatus::Active->value)
            ->where('id', '!=', $user->id)
            ->count() === 0;
    }

    public function getUsers(): LengthAwarePaginator
    {
        $query = User::query()->orderBy('name');

        if ($this->roleFilter !== '') {
            $query->where('role', $this->roleFilter);
        }

        if ($this->statusFilter !== '') {
            $query->where('status', $this->statusFilter);
        }

        $q = trim($this->search);
        if ($q !== '') {
            $query->where(function (Builder $sub) use ($q): void {
                $sub->where('name', 'like', '%'.$q.'%')
                    ->orWhere('email', 'like', '%'.$q.'%')
                    ->orWhere('phone', 'like', '%'.$q.'%');
            });
        }

        return $query->paginate(30);
    }

    public function initialsFor(User $user): string
    {
        $parts = preg_split('/\s+/', trim((string) $user->name)) ?: [];
        $out = collect($parts)->filter()->take(2)->map(fn (string $p): string => mb_strtoupper(mb_substr($p, 0, 1)))->implode('');

        return $out !== '' ? $out : 'U';
    }

    public function lastLoginLabel(User $user): string
    {
        if (! $user->last_login_at) {
            return 'Never signed in';
        }

        return 'Last login '.ErpDate::formatDhaka($user->last_login_at, 'd M Y, g:i A');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
