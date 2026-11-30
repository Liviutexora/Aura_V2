<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureAdministrator;
use App\Http\Middleware\EnsureCurrentUserSession;
use App\Http\Middleware\EnsureSuperAdmin;
use App\Http\Middleware\PreventPrivateResponseCaching;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->authenticateSessions();
        $middleware->web(prepend: [PreventPrivateResponseCaching::class]);
        $middleware->web(append: [EnsureCurrentUserSession::class]);
        $middleware->prependToPriorityList(AuthenticatesSessions::class, EnsureCurrentUserSession::class);

        $middleware->alias([
            'active' => EnsureActiveUser::class,
            'administrator' => EnsureAdministrator::class,
            'super_admin' => EnsureSuperAdmin::class,
        ]);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin/*') || $request->is('admin')
            ? route('aura.admin.login')
            : route('aura.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['code', 'token', 'answer']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
