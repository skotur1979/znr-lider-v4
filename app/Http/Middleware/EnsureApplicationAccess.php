<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureApplicationAccess
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        /*
         * Logout uvijek mora ostati dostupan.
         */
        if (
            $request->routeIs(
                'filament.*.auth.logout'
            )
        ) {
            return $next($request);
        }

        /*
         * Fail closed:
         * autentificirani korisnik mora zadovoljiti
         * centralnu User::canAccessApplication()
         * provjeru.
         */
        if (
            ! method_exists(
                $user,
                'canAccessApplication'
            )
            || ! $user->canAccessApplication()
        ) {
            /*
             * Bearer token nije web session.
             *
             * Kod Sanctum API zahtjeva ne smijemo pozivati
             * logout() nad aktivnim RequestGuardom.
             *
             * Token ostaje u bazi, ali ga app.access
             * blokira na svakom zahtjevu dok korisnik
             * nema pravo pristupa aplikaciji.
             */
            if (! $request->bearerToken()) {
                Auth::guard('web')->logout();

                if ($request->hasSession()) {
                    $request
                        ->session()
                        ->invalidate();

                    $request
                        ->session()
                        ->regenerateToken();
                }
            }

            if ($request->expectsJson()) {
                return response()->json(
                    [
                        'message' =>
                            'Korisnički račun nema pristup aplikaciji.',
                    ],
                    403
                );
            }

            return redirect()
                ->route(
                    'filament.admin.auth.login'
                )
                ->with(
                    'status',
                    'Korisnički račun nema pristup aplikaciji.'
                );
        }

        return $next($request);
    }
}