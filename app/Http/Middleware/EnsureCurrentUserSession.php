<?php

namespace App\Http\Middleware;

use App\Services\PushSubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureCurrentUserSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($user = $request->user()) {
            $current = $user->fresh();
            if ($current && ! $request->session()->has('auth_version') && Auth::viaRemember()) {
                $request->session()->put('auth_version', (int) $current->auth_version);
            }
            if (! $current || (int) $request->session()->get('auth_version', 0) !== (int) $current->auth_version) {
                if ($current) {
                    app(PushSubscriptionService::class)->revokeSession($current, $request->session()->getId());
                }
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return $request->expectsJson()
                    ? response()->json(['message' => 'Autentificarea este necesară.'], 401)
                    : redirect()->route('aura.login');
            }
            Auth::setUser($current);
        }

        return $next($request);
    }
}
