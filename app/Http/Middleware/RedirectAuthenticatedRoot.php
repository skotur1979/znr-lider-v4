<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectAuthenticatedRoot
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        if (Filament::auth()->check()) {
            return redirect()->route(
                'filament.admin.pages.dashboard'
            );
        }

        return $next($request);
    }
}
