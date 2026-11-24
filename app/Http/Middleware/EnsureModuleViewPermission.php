<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureModuleViewPermission
{
    public function handle(
        Request $request,
        Closure $next,
        string $moduleKey
    ): Response {
        $user = $request->user();

        if (
            ! $user
            || ! method_exists(
                $user,
                'canViewModuleRecords'
            )
            || ! $user->canViewModuleRecords(
                $moduleKey
            )
        ) {
            return response()->json(
                [
                    'message' =>
                        'Nemate dopuštenje za pregled ovog modula.',
                ],
                403
            );
        }

        return $next($request);
    }
}