<?php

use App\Http\Middleware\EnsureApplicationAccess;
use App\Http\Middleware\EnsureLegalAccepted;
use App\Http\Middleware\EnsureSuperAdminEmail2FA;
use App\Http\Middleware\SessionTimeout;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use App\Http\Middleware\EnsureModuleViewPermission;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
            /*
            * Neprijavljene korisnike preusmjeri
            * na Filament admin prijavu.
            */
            $middleware->redirectGuestsTo(
                fn () => route('filament.admin.auth.login')
            );

            $middleware->alias([
                'app.access' =>
                    EnsureApplicationAccess::class,

            'session.timeout' =>
                SessionTimeout::class,

            'module.view' =>
                EnsureModuleViewPermission::class,

            'legal.accepted' =>
                EnsureLegalAccepted::class,

            'superadmin.email2fa' =>
                EnsureSuperAdminEmail2FA::class,

            'abilities' =>
                CheckAbilities::class,

            'ability' =>
                CheckForAnyAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();