<?php

namespace App\Filament\Pages\Auth;

use App\Enums\UserRole;
use App\Rules\StrongPasswordRule;
use App\Services\ActivityLogger;
use App\Services\SessionRevocationService;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Hash;

class ForcePasswordChange extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $view = 'filament.pages.auth.force-password-change';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'force-password-change';

    protected static ?string $title = 'Change Password Required';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) Filament::auth()->user()?->must_change_password;
    }

    public function mount(): void
    {
        if (! static::canAccess()) {
            $this->redirect(Filament::getUrl());

            return;
        }

        $this->form->fill();
    }

    public function form(Form $form): Form
    {
        $user = Filament::auth()->user();
        $role = $user?->role ?? UserRole::SalesManager;
        $minLength = $role->minPasswordLength();

        return $form
            ->schema([
                TextInput::make('current_password')
                    ->label('Temporary / Current Password')
                    ->password()
                    ->revealable()
                    ->required()
                    ->currentPassword(),
                TextInput::make('new_password')
                    ->label("New Password (min {$minLength} chars, upper, lower, digit, symbol)")
                    ->password()
                    ->revealable()
                    ->required()
                    ->different('current_password')
                    ->rules([new StrongPasswordRule($role)])
                    ->same('new_password_confirmation'),
                TextInput::make('new_password_confirmation')
                    ->label('Confirm New Password')
                    ->password()
                    ->revealable()
                    ->required(),
            ])
            ->statePath('data');
    }

    public function submit(): void
    {
        $user = Filament::auth()->user();

        if (! $user) {
            return;
        }

        $data = $this->form->getState();

        $user->forceFill([
            'password' => Hash::make((string) $data['new_password']),
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        // Revoke all active sessions on password change (Section 6.3), then start fresh authenticated session.
        app(SessionRevocationService::class)->revokeAllForUser($user);

        Filament::auth()->login($user);
        session()->regenerate();

        app(ActivityLogger::class)->log(
            'PASSWORD_CHANGED',
            "User [{$user->email}] completed mandatory first-login password change.",
            $user,
            'user',
            $user->id,
            request()->ip()
        );

        Notification::make()
            ->title('Password updated successfully.')
            ->success()
            ->send();

        $this->redirect(Filament::getUrl());
    }
}
