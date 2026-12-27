<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\SessionRevocationService;
use App\Support\ErpDate;
use App\Support\WhatsappLink;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $this->statusFilter = in_array($status, ['', 'active', 'inactive'], true) ? $status : '';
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

    public function getResetPasswordUrl(User $user): string
    {
        return UserResource::getUrl('edit', ['record' => $user]).'#security';
    }

    /**
     * @return array{all: int, active: int, inactive: int}
     */
    public function getSummaryCounts(): array
    {
        $row = User::query()
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw("SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_count")
            ->selectRaw("SUM(CASE WHEN status != 'active' THEN 1 ELSE 0 END) as inactive_count")
            ->first();

        return [
            'all' => (int) ($row?->total_count ?? 0),
            'active' => (int) ($row?->active_count ?? 0),
            'inactive' => (int) ($row?->inactive_count ?? 0),
        ];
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
        $query = User::query()
            // Active users first, Inactive users muted below; Super Admin first, then by role, then name
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END ASC")
            ->orderByRaw("CASE role
                WHEN 'super_admin' THEN 1
                WHEN 'admin' THEN 2
                WHEN 'showroom_manager' THEN 3
                WHEN 'sales_manager' THEN 4
                WHEN 'factory_manager' THEN 5
                ELSE 9 END ASC")
            ->orderBy('name');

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

    /**
     * Batch-load push subscription counts per user if the table exists.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, int>|null
     */
    public function getPushDeviceCounts(array $userIds): ?array
    {
        if ($userIds === [] || ! Schema::hasTable('push_subscriptions')) {
            return null;
        }

        return DB::table('push_subscriptions')
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, COUNT(*) as cnt')
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id')
            ->map(fn ($v): int => (int) $v)
            ->all();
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
            return 'Never';
        }

        $nowDhaka = ErpDate::nowDhaka();
        $dtDhaka = ErpDate::toDhaka($user->last_login_at);

        if ($dtDhaka->toDateString() === $nowDhaka->toDateString()) {
            return 'Today '.$dtDhaka->format('g:i A');
        }

        if ($dtDhaka->toDateString() === $nowDhaka->copy()->subDay()->toDateString()) {
            return 'Yesterday';
        }

        $days = max(2, (int) $dtDhaka->copy()->startOfDay()->diffInDays($nowDhaka->copy()->startOfDay()));

        return "{$days} days ago";
    }

    public function telUrl(?string $phone): ?string
    {
        $intl = WhatsappLink::normalizeBangladeshPhone($phone);
        if ($intl) {
            return 'tel:+'.$intl;
        }

        $clean = preg_replace('/[^\d+]/', '', trim((string) $phone));

        return $clean !== '' ? 'tel:'.$clean : null;
    }

    public function whatsappUrl(?string $phone): ?string
    {
        $intl = WhatsappLink::normalizeBangladeshPhone($phone);

        return $intl ? 'https://wa.me/'.$intl : null;
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
