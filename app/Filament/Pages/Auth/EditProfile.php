<?php

namespace App\Filament\Pages\Auth;

use App\Enums\UserRole;
use App\Http\Middleware\EnforceRoleIdleTimeout;
use App\Models\User;
use App\Rules\StrongPasswordRule;
use App\Services\ActivityLogger;
use App\Services\ImageOptimizationService;
use App\Services\SessionRevocationService;
use App\Support\DeployedVersion;
use App\Support\ErpDate;
use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Auth\EditProfile as BaseEditProfile;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class EditProfile extends BaseEditProfile
{
    use WithFileUploads;

    protected static string $view = 'filament.pages.auth.edit-profile';

    public string $profileName = '';

    public string $profileEmail = '';

    public bool $editingPersonalInfo = false;

    public bool $editingPassword = false;

    public string $currentPassword = '';

    public string $newPassword = '';

    public string $newPasswordConfirmation = '';

    /** @var TemporaryUploadedFile|null */
    public $avatarUpload = null;

    public bool $notificationSoundEnabled = true;

    public bool $notificationVibrateEnabled = true;

    public static function getLabel(): string
    {
        return 'My Profile';
    }

    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return null;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function mount(): void
    {
        parent::mount();

        /** @var User $user */
        $user = $this->getUser();
        $this->profileName = (string) $user->name;
        $this->profileEmail = (string) $user->email;
        $this->notificationSoundEnabled = (bool) ($user->notification_sound_enabled ?? true);
        $this->notificationVibrateEnabled = (bool) ($user->notification_vibrate_enabled ?? true);

        if (request()->query('change_password') === '1') {
            $this->editingPassword = true;
        }
    }

    public function form(Form $form): Form
    {
        /** @var User $user */
        $user = $this->getUser();
        $role = $user->role ?? UserRole::SalesManager;
        $minLength = $role->minPasswordLength();

        return $form
            ->inlineLabel(false)
            ->schema([
                Section::make('Profile Information')
                    ->description('Update your display name, email address, and profile photo.')
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema([
                        FileUpload::make('avatar_url')
                            ->label('Profile Photo')
                            ->image()
                            ->imageEditor()
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                            ->disk('public')
                            ->directory('avatars')
                            ->maxSize(15360)
                            ->imageResizeMode('cover')
                            ->imageCropAspectRatio('1:1')
                            ->imageResizeTargetWidth('600')
                            ->columnSpanFull(),

                        $this->getNameFormComponent()
                            ->label('Name'),

                        $this->getEmailFormComponent()
                            ->label('Email'),

                        TextInput::make('phone')
                            ->label('Phone')
                            ->tel()
                            ->extraInputAttributes(['inputmode' => 'tel'])
                            ->disabled()
                            ->dehydrated(false),

                        TextInput::make('role_display')
                            ->label('Role')
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn (): string => $role->label()),
                    ]),

                Section::make('Change Password (Optional)')
                    ->description('Leave blank to keep your current password. At least 8 characters.')
                    ->columns(['default' => 1, 'lg' => 3])
                    ->schema([
                        TextInput::make('current_password')
                            ->label('Current Password')
                            ->password()
                            ->revealable(filament()->arePasswordsRevealable())
                            ->required(fn (Get $get): bool => filled($get('password')))
                            ->currentPassword()
                            ->dehydrated(false),

                        $this->getPasswordFormComponent()
                            ->label('New Password'),

                        $this->getPasswordConfirmationFormComponent()
                            ->label('Confirm New Password'),
                    ]),
            ]);
    }

    protected function getPasswordFormComponent(): Component
    {
        /** @var User $user */
        $user = $this->getUser();
        $role = $user->role ?? UserRole::SalesManager;

        return TextInput::make('password')
            ->label('New Password')
            ->helperText('At least 8 characters')
            ->password()
            ->revealable(filament()->arePasswordsRevealable())
            ->rule(StrongPasswordRule::forUser($user))
            ->autocomplete('new-password')
            ->dehydrated(fn ($state): bool => filled($state))
            ->dehydrateStateUsing(fn ($state): string => Hash::make((string) $state))
            ->live(debounce: 500)
            ->same('passwordConfirmation');
    }

    public function startEditPersonalInfo(): void
    {
        /** @var User $user */
        $user = $this->getUser();
        $this->profileName = (string) $user->name;
        $this->profileEmail = (string) $user->email;
        $this->resetErrorBag(['profileName', 'profileEmail']);
        $this->editingPersonalInfo = true;
    }

    public function cancelEditPersonalInfo(): void
    {
        /** @var User $user */
        $user = $this->getUser();
        $this->profileName = (string) $user->name;
        $this->profileEmail = (string) $user->email;
        $this->resetErrorBag(['profileName', 'profileEmail']);
        $this->editingPersonalInfo = false;
    }

    public function savePersonalInfo(): void
    {
        /** @var User $user */
        $user = $this->getUser();

        $validated = $this->validate([
            'profileName' => ['required', 'string', 'max:255'],
            'profileEmail' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
        ], [], [
            'profileName' => 'name',
            'profileEmail' => 'email',
        ]);

        $user->update([
            'name' => trim($validated['profileName']),
            'email' => trim($validated['profileEmail']),
        ]);

        $user->refresh();
        $this->profileName = (string) $user->name;
        $this->profileEmail = (string) $user->email;
        $this->data['name'] = $this->profileName;
        $this->data['email'] = $this->profileEmail;
        $this->editingPersonalInfo = false;

        app(ActivityLogger::class)->log(
            'PROFILE_UPDATED',
            "Updated own profile [{$user->email}].",
            $user,
            'user',
            $user->id
        );

        Notification::make()
            ->title('Personal info saved')
            ->success()
            ->send();
    }

    public function togglePasswordForm(): void
    {
        $this->editingPassword = ! $this->editingPassword;
        if (! $this->editingPassword) {
            $this->resetPasswordFields();
        }
    }

    public function cancelPasswordEdit(): void
    {
        $this->editingPassword = false;
        $this->resetPasswordFields();
    }

    public function savePassword(): void
    {
        /** @var User $user */
        $user = $this->getUser();
        $role = $user->role ?? UserRole::SalesManager;

        $this->validate([
            'currentPassword' => ['required', 'current_password'],
            'newPassword' => ['required', 'string', StrongPasswordRule::forUser($user)],
            'newPasswordConfirmation' => ['required', 'same:newPassword'],
        ], [
            'newPasswordConfirmation.same' => 'The confirmation does not match the new password.',
        ], [
            'currentPassword' => 'current password',
            'newPassword' => 'new password',
            'newPasswordConfirmation' => 'confirm new password',
        ]);

        $user->update([
            'password' => Hash::make($this->newPassword),
            'password_changed_at' => now(),
        ]);

        app(SessionRevocationService::class)->revokeAllForUser($user);
        Filament::auth()->login($user, true);
        session()->regenerate();
        session([EnforceRoleIdleTimeout::SESSION_KEY => now()->timestamp]);

        app(ActivityLogger::class)->log(
            'PASSWORD_CHANGED',
            "Password changed for user {$user->name} [{$user->email}].",
            $user,
            'user',
            $user->id
        );

        $this->resetPasswordFields();
        $this->editingPassword = false;
        $this->dispatch('erp-password-saved');

        Notification::make()
            ->title('Password changed. Other devices were signed out.')
            ->success()
            ->send();
    }

    public function saveAvatar(): void
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->validate([
            'avatarUpload' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp,gif', 'max:15360'],
        ], [
            'avatarUpload.max' => 'Photo is too large. Please try a smaller image.',
            'avatarUpload.mimes' => 'Only JPG, PNG, WebP, or GIF images are allowed.',
            'avatarUpload.image' => 'Please select a valid image file.',
        ]);

        $oldPath = $user->avatar_url;
        $storedPath = $this->avatarUpload->store('avatars', 'public');

        if ($storedPath) {
            $optimized = app(ImageOptimizationService::class)->optimizeDiskImage('public', $storedPath);
            $finalPath = $optimized['path'] ?? $storedPath;

            $user->update(['avatar_url' => $finalPath]);
            $this->data['avatar_url'] = $finalPath;

            if ($oldPath && $oldPath !== $finalPath) {
                $this->deleteAvatarFiles($oldPath);
            }

            app(ActivityLogger::class)->log(
                'PROFILE_UPDATED',
                "Updated own profile photo [{$user->email}].",
                $user,
                'user',
                $user->id
            );

            Notification::make()
                ->title('Profile photo updated')
                ->success()
                ->send();
        }

        $this->avatarUpload = null;
    }

    public function cancelAvatarUpload(): void
    {
        $this->avatarUpload = null;
        $this->resetErrorBag(['avatarUpload']);
    }

    public function removeAvatar(): void
    {
        /** @var User $user */
        $user = $this->getUser();
        $oldPath = $user->avatar_url;

        if (! $oldPath) {
            return;
        }

        $user->update(['avatar_url' => null]);
        $this->data['avatar_url'] = null;
        $this->deleteAvatarFiles($oldPath);

        app(ActivityLogger::class)->log(
            'PROFILE_UPDATED',
            "Removed own profile photo [{$user->email}].",
            $user,
            'user',
            $user->id
        );

        Notification::make()
            ->title('Profile photo removed')
            ->success()
            ->send();
    }

    public function toggleNotificationSound(): void
    {
        /** @var User $user */
        $user = $this->getUser();
        $next = ! $this->notificationSoundEnabled;
        $user->update(['notification_sound_enabled' => $next]);
        $this->notificationSoundEnabled = $next;

        $this->dispatch('erp-notif-prefs-updated', sound: $this->notificationSoundEnabled, vibrate: $this->notificationVibrateEnabled);

        Notification::make()
            ->title($next ? 'Notification sound enabled' : 'Notification sound muted')
            ->success()
            ->send();
    }

    public function toggleNotificationVibrate(): void
    {
        /** @var User $user */
        $user = $this->getUser();
        $next = ! $this->notificationVibrateEnabled;
        $user->update(['notification_vibrate_enabled' => $next]);
        $this->notificationVibrateEnabled = $next;

        $this->dispatch('erp-notif-prefs-updated', sound: $this->notificationSoundEnabled, vibrate: $this->notificationVibrateEnabled);

        Notification::make()
            ->title($next ? 'Notification vibration enabled' : 'Notification vibration turned off')
            ->success()
            ->send();
    }

    public function signOut(): mixed
    {
        Filament::auth()->logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->to(Filament::getLoginUrl());
    }

    public function getProfileMetaProperty(): array
    {
        /** @var User $user */
        $user = $this->getUser()->fresh() ?? $this->getUser();
        $role = $user->role ?? UserRole::SalesManager;
        $parts = preg_split('/\s+/', trim((string) $user->name)) ?: [];
        $initials = collect($parts)
            ->filter()
            ->take(2)
            ->map(fn (string $p): string => mb_strtoupper(mb_substr($p, 0, 1)))
            ->implode('');

        $lastLoginFormatted = $user->last_login_at
            ? ErpDate::toDhaka($user->last_login_at)->format('j M Y, g:i A')
            : null;

        return [
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'phone' => (string) ($user->phone ?? ''),
            'role_label' => $role->label(),
            'role_value' => $role->value,
            'is_active' => $user->isActive(),
            'status_label' => $user->status?->label() ?? 'Active',
            'avatar_url' => $user->getFilamentAvatarUrl(),
            'has_avatar' => filled($user->avatar_url),
            'initials' => $initials !== '' ? $initials : 'U',
            'min_password_length' => $role->minPasswordLength(),
            'last_login' => $lastLoginFormatted,
            'deployed_version' => $role === UserRole::SuperAdmin ? DeployedVersion::label() : null,
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, [
            'name',
            'email',
            'avatar_url',
            'password',
        ]);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $passwordChanged = array_key_exists('password', $data) && filled($data['password']);
        if ($passwordChanged) {
            $data['password_changed_at'] = now();
        }

        $record->update($data);

        if ($passwordChanged) {
            /** @var User $record */
            app(SessionRevocationService::class)->revokeAllForUser($record);
            Filament::auth()->login($record, true);
            session()->regenerate();
            session([EnforceRoleIdleTimeout::SESSION_KEY => now()->timestamp]);
        }

        /** @var User $record */
        app(ActivityLogger::class)->log(
            'PROFILE_UPDATED',
            "Updated own profile [{$record->email}].",
            $record,
            'user',
            $record->id
        );

        return $record;
    }

    protected function getRedirectUrl(): ?string
    {
        return Filament::getProfileUrl();
    }

    private function resetPasswordFields(): void
    {
        $this->currentPassword = '';
        $this->newPassword = '';
        $this->newPasswordConfirmation = '';
        $this->resetErrorBag(['currentPassword', 'newPassword', 'newPasswordConfirmation']);
    }

    private function deleteAvatarFiles(string $path): void
    {
        $disk = Storage::disk('public');
        if ($disk->exists($path)) {
            $disk->delete($path);
        }

        $thumb = ImageOptimizationService::thumbnailPathFor($path);
        if ($thumb !== '' && $disk->exists($thumb)) {
            $disk->delete($thumb);
        }
    }
}
