<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')
    ->middleware([
        'auth:sanctum',
        'app.access',
        'abilities:api:read',
        'throttle:60,1',
    ])
    ->group(function (): void {
        Route::get('/me', function (Request $request) {
            $user = $request->user();

            return response()->json([
                'data' => [
                    'id' => (int) $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'organization_name' =>
                        $user->organization_name,
                ],
            ]);
        })->name('api.v1.me');
    });