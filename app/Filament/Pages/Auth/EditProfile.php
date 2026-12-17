<?php

namespace App\Filament\Pages\Auth;

use App\Enums\UserRole;
use App\Http\Middleware\EnforceRoleIdleTimeout;
use App\Models\User;
use App\Rules\StrongPasswordRule;
use App\Services\ActivityLogger;
use App\Services\SessionRevocationService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Pages\Auth\EditProfile as BaseEditProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;

class EditProfile extends BaseEditProfile
{
    public static function getLabel(): string
    {
        return 'My Profile';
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
                            ->avatar()
                            ->image()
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
                            ->disabled()
                            ->dehydrated(false),

                        TextInput::make('role_display')
                            ->label('Role')
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn (): string => $role->label()),
                    ]),

                Section::make('Change Password (Optional)')
                    ->description("Leave blank to keep your current password. Minimum {$minLength} characters with uppercase, lowercase, number, and symbol.")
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
            ->password()
            ->revealable(filament()->arePasswordsRevealable())
            ->rule(new StrongPasswordRule($role))
            ->autocomplete('new-password')
            ->dehydrated(fn ($state): bool => filled($state))
            ->dehydrateStateUsing(fn ($state): string => Hash::make((string) $state))
            ->live(debounce: 500)
            ->same('passwordConfirmation');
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
            Filament::auth()->login($record);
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
}
