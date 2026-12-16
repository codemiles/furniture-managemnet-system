<?php

namespace App\Http\Middleware;

use App\Services\ActivityLogger;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    public function __construct(
        private readonly ActivityLogger $activityLogger,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if ($user && ! $user->isActive()) {
            $this->activityLogger->log(
                'SESSION_REVOKED_INACTIVE',
                "Session terminated because user [{$user->email}] is inactive.",
                $user,
                'user',
                $user->id,
                $request->ip()
            );

            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->to(Filament::getLoginUrl())
                ->withErrors(['login' => 'Your account has been deactivated.']);
        }

        return $next($request);
    }
}
