<?php

namespace App\Services\Auth;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\NotificationService;
use Illuminate\Support\Facades\RateLimiter;

class LoginLockoutService
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
        private readonly NotificationService $notificationService,
    ) {}

    public function isLocked(?User $user, string $ipAddress): bool
    {
        if ($user && $user->isLocked()) {
            return true;
        }

        $maxAttempts = (int) config('erp.security.max_failed_attempts', 5);

        return RateLimiter::tooManyAttempts($this->ipKey($ipAddress), $maxAttempts);
    }

    public function secondsRemaining(?User $user, string $ipAddress): int
    {
        $userSeconds = ($user && $user->locked_until && $user->locked_until->isFuture())
            ? max(1, (int) now()->diffInSeconds($user->locked_until, false))
            : 0;

        $ipSeconds = RateLimiter::availableIn($this->ipKey($ipAddress));

        return max($userSeconds, $ipSeconds);
    }

    public function recordFailure(?User $user, string $identifier, string $ipAddress): bool
    {
        $maxAttempts = (int) config('erp.security.max_failed_attempts', 5);
        $windowSeconds = (int) config('erp.security.attempt_window_minutes', 10) * 60;
        $lockoutMinutes = (int) config('erp.security.lockout_minutes', 15);

        RateLimiter::hit($this->ipKey($ipAddress), $lockoutMinutes * 60);

        if (! $user) {
            $this->activityLogger->log(
                'LOGIN_FAILED',
                "Failed login attempt for unknown identifier [{$identifier}].",
                null,
                'user',
                null,
                $ipAddress
            );

            return RateLimiter::tooManyAttempts($this->ipKey($ipAddress), $maxAttempts);
        }

        $windowExpired = $user->first_failed_login_at === null
            || $user->first_failed_login_at->lt(now()->subSeconds($windowSeconds));

        $attempts = $windowExpired ? 1 : ($user->failed_login_attempts + 1);

        $user->failed_login_attempts = $attempts;
        $user->first_failed_login_at = $windowExpired ? now() : $user->first_failed_login_at;

        $lockedNow = false;
        if ($attempts >= $maxAttempts) {
            $user->locked_until = now()->addMinutes($lockoutMinutes);
            $lockedNow = true;
        }

        $user->save();

        if ($lockedNow) {
            $this->activityLogger->log(
                'ACCOUNT_LOCKED',
                "Account [{$user->email}] locked for {$lockoutMinutes} minutes after {$attempts} failed attempts.",
                $user,
                'user',
                $user->id,
                $ipAddress
            );

            $this->notificationService->notifyRole(
                UserRole::SuperAdmin,
                'Security Alert: Account Locked',
                "User {$user->name} ({$user->email}) has been locked for {$lockoutMinutes} minutes after {$attempts} failed login attempts from IP {$ipAddress}.",
                'security',
                $user->id
            );
        } else {
            $this->activityLogger->log(
                'LOGIN_FAILED',
                "Failed login attempt ({$attempts}/{$maxAttempts}) for [{$user->email}].",
                $user,
                'user',
                $user->id,
                $ipAddress
            );
        }

        return $lockedNow || $this->isLocked($user, $ipAddress);
    }

    public function clearFailures(User $user, string $ipAddress): void
    {
        $user->forceFill([
            'failed_login_attempts' => 0,
            'first_failed_login_at' => null,
            'locked_until' => null,
        ])->save();

        RateLimiter::clear($this->ipKey($ipAddress));
    }

    private function ipKey(string $ipAddress): string
    {
        return 'erp_login_ip:'.sha1($ipAddress);
    }
}
