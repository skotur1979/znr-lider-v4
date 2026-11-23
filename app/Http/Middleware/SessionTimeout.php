<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class SessionTimeout
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $timeoutMinutes = max(
            1,
            (int) config(
                'security.admin_timeout_minutes',
                30
            )
        );

        $now = now()->timestamp;

        $lastActivity = (int) $request
            ->session()
            ->get(
                'app_last_activity_at',
                0
            );

        if (
            $lastActivity > 0
            && ($now - $lastActivity)
                >= ($timeoutMinutes * 60)
        ) {
            Auth::logout();

            $request
                ->session()
                ->invalidate();

            $request
                ->session()
                ->regenerateToken();

            return redirect()
                ->route(
                    'filament.admin.auth.login'
                )
                ->with(
                    'status',
                    'Sesija je istekla zbog neaktivnosti. Prijavite se ponovno.'
                );
        }

        /*
         * Aktivnost pripada konkretnoj browser sessioni,
         * ne globalno korisniku u bazi.
         */
        $request
            ->session()
            ->put(
                'app_last_activity_at',
                $now
            );

        return $next($request);
    }
}