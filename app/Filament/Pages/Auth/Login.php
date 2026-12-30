<?php

namespace App\Filament\Pages\Auth;

use App\Http\Middleware\EnforceRoleIdleTimeout;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Auth\LoginLockoutService;
use App\Services\Auth\MathChallengeService;
use App\Support\BangladeshPhone;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\View as ViewComponent;
use Filament\Forms\Form;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Pages\Auth\Login as BaseLogin;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class Login extends BaseLogin
{
    protected static string $view = 'filament.pages.auth.login';

    public string $challengeQuestion = '';

    public function hasLogo(): bool
    {
        return false;
    }

    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return null;
    }

    public function mount(): void
    {
        parent::mount();

        $this->issueFreshChallenge();
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('login')
                    ->label('Email or Phone')
                    ->placeholder('you@example.com or 01XXXXXXXXX')
                    ->required()
                    ->autocomplete('username')
                    ->extraInputAttributes(['autocapitalize' => 'none', 'spellcheck' => 'false'])
                    ->autofocus(),
                TextInput::make('password')
                    ->label('Password')
                    ->placeholder('Enter your password')
                    ->password()
                    ->revealable(true)
                    ->required()
                    ->autocomplete('current-password'),
                ViewComponent::make('filament.pages.auth.math-banner'),
                TextInput::make('challenge_answer')
                    ->label('Math Answer')
                    ->required()
                    ->autocomplete('off')
                    ->placeholder('Type the number')
                    ->extraInputAttributes(['inputmode' => 'numeric', 'pattern' => '[0-9]*']),
                Checkbox::make('remember')
                    ->label('Keep me signed in')
                    ->default(true),
            ])
            ->statePath('data');
    }

    public function authenticate(): ?LoginResponse
    {
        $data = $this->form->getState();
        $login = trim((string) ($data['login'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $answer = (string) ($data['challenge_answer'] ?? '');
        $ip = (string) request()->ip();

        /** @var LoginLockoutService $lockout */
        $lockout = app(LoginLockoutService::class);
        /** @var MathChallengeService $math */
        $math = app(MathChallengeService::class);
        /** @var ActivityLogger $logger */
        $logger = app(ActivityLogger::class);

        $normalizedEmail = mb_strtolower($login);
        $cleanedPhone = str_contains($login, '@') ? '' : BangladeshPhone::clean($login);
        $normalizedPhone = $cleanedPhone !== '' ? $cleanedPhone : null;

        $phoneCandidates = array_values(array_unique(array_filter([
            $login,
            $normalizedPhone,
            $normalizedPhone ? '+88'.$normalizedPhone : null,
            $normalizedPhone ? '88'.$normalizedPhone : null,
        ])));

        $user = User::query()
            ->where(function ($q) use ($login, $normalizedEmail, $phoneCandidates): void {
                $q->whereRaw('LOWER(email) = ?', [$normalizedEmail])
                    ->orWhere('email', $login)
                    ->orWhereIn('phone', $phoneCandidates);
            })
            ->first();

        $floodKey = 'erp_login_flood:'.sha1($ip);
        if (RateLimiter::tooManyAttempts($floodKey, 25)) {
            $this->issueFreshChallenge(clearAnswerOnly: true);

            throw ValidationException::withMessages([
                'data.login' => 'Too many login requests from your IP. Please wait a few minutes.',
            ]);
        }

        if ($lockout->isLocked($user, $ip)) {
            $minutes = max(1, (int) ceil($lockout->secondsRemaining($user, $ip) / 60));
            $this->issueFreshChallenge(clearAnswerOnly: true);

            throw ValidationException::withMessages([
                'data.login' => "Too many failed login attempts. Account is locked for {$minutes} minute(s).",
            ]);
        }

        $challengeId = (string) session('auth_challenge_id', '');
        $mathOk = $challengeId !== '' && $math->verify($challengeId, null, $answer, $ip);

        if (! $mathOk) {
            RateLimiter::hit($floodKey, 300);
            if ($user) {
                $logger->log(
                    'MATH_CHALLENGE_FAILED',
                    "Failed or expired math challenge for [{$user->email}].",
                    $user,
                    'user',
                    $user->id,
                    $ip
                );
            }

            $this->issueFreshChallenge(clearAnswerOnly: true);

            throw ValidationException::withMessages([
                'data.challenge_answer' => 'Incorrect or expired math answer. Please solve the new question.',
            ]);
        }

        if (! $user || ! Hash::check($password, $user->password)) {
            $lockedNow = $lockout->recordFailure($user, $login, $ip);
            $this->issueFreshChallenge(clearAnswerOnly: true);

            $message = $lockedNow
                ? 'Too many failed attempts. Your account has been locked for 15 minutes and Super Admin has been notified.'
                : __('filament-panels::pages/auth/login.messages.failed');

            throw ValidationException::withMessages([
                'data.login' => $message,
            ]);
        }

        if (! $user->isActive()) {
            $logger->log(
                'LOGIN_BLOCKED_INACTIVE',
                "Inactive user [{$user->email}] attempted to log in.",
                $user,
                'user',
                $user->id,
                $ip
            );

            $this->issueFreshChallenge(clearAnswerOnly: true);

            throw ValidationException::withMessages([
                'data.login' => 'Your account is currently inactive. Contact the Super Admin.',
            ]);
        }

        session()->forget(['auth_challenge_id', 'auth_challenge_question']);

        $lockout->clearFailures($user, $ip);
        RateLimiter::clear($floodKey);

        $remember = array_key_exists('remember', $data) ? (bool) $data['remember'] : true;
        Filament::auth()->login($user, $remember);
        session()->regenerate();
        session([EnforceRoleIdleTimeout::SESSION_KEY => now()->timestamp]);

        $user->forceFill(['last_login_at' => now()])->save();

        $logger->log(
            'LOGIN_SUCCESS',
            "User [{$user->email}] signed in successfully.",
            $user,
            'user',
            $user->id,
            $ip
        );

        return app(LoginResponse::class);
    }

    public function refreshChallenge(): void
    {
        $this->issueFreshChallenge(clearAnswerOnly: true);
    }

    private function issueFreshChallenge(bool $clearAnswerOnly = false): void
    {
        $challenge = app(MathChallengeService::class)->issue(null, (string) request()->ip());

        session([
            'auth_challenge_id' => $challenge->id,
            'auth_challenge_question' => $challenge->question,
        ]);

        $this->challengeQuestion = $challenge->question;

        if ($clearAnswerOnly) {
            $this->data['challenge_answer'] = '';
        } else {
            $this->form->fill(['remember' => true]);
        }
    }

    protected function getAuthenticateFormAction(): Action
    {
        return Action::make('authenticate')
            ->label('Sign In')
            ->submit('authenticate');
    }
}
