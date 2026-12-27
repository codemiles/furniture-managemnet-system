<?php

namespace App\Http\Middleware;

use App\Services\ActivityLogger;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceRoleIdleTimeout
{
    public const SESSION_KEY = 'erp_last_activity_at';

    public function __construct(
        private readonly ActivityLogger $activityLogger,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if (! $user) {
            return $next($request);
        }

        $timeoutSeconds = max(43200, (int) ($user->role?->idleTimeoutMinutes() ?? 43200)) * 60;
        $lastActivity = $request->session()->get(self::SESSION_KEY);
        $now = now()->timestamp;

        if (is_numeric($lastActivity) && ($now - (int) $lastActivity) > $timeoutSeconds) {
            $this->activityLogger->log(
                'IDLE_TIMEOUT_LOGOUT',
                "User [{$user->email}] logged out due to inactivity.",
                $user,
                'user',
                $user->id,
                $request->ip()
            );

            Filament::auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson() || $request->routeIs('erp.notifications.live')) {
                return response()->json(['message' => 'Session expired due to inactivity.'], 401);
            }

            return redirect()->to(Filament::getLoginUrl())
                ->with('status', 'You were logged out due to inactivity.');
        }

        if (! $request->routeIs('erp.notifications.live')) {
            $request->session()->put(self::SESSION_KEY, $now);
        }

        return $next($request);
    }
}
