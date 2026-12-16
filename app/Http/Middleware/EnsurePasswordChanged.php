<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Filament::auth()->user();

        if (! $user || ! $user->must_change_password) {
            return $next($request);
        }

        $routeName = $request->route()?->getName() ?? '';

        if (
            str_contains($routeName, 'force-password-change')
            || str_contains($routeName, 'auth.logout')
        ) {
            return $next($request);
        }

        return redirect()->route('filament.admin.pages.force-password-change');
    }
}
