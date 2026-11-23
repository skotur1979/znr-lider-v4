<?php

use App\Http\Middleware\EnsureSuperAdminEmail2FA;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\EnsureApplicationAccess;
use App\Http\Middleware\EnsureLegalAccepted;
use App\Http\Middleware\SessionTimeout;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'app.access' =>
                EnsureApplicationAccess::class,

            'session.timeout' =>
                SessionTimeout::class,

            'legal.accepted' =>
                EnsureLegalAccepted::class,

            'superadmin.email2fa' =>
                EnsureSuperAdminEmail2FA::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();