<?php

use App\Http\Controllers\Api\V1\EmployeeController;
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

        /*
         * API - podaci prijavljenog korisnika.
         */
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

        /*
         * Employees API - samo pregled podataka.
         *
         * Dodatna provjera:
         * employees -> view dozvola.
         *
         * Tenant scope provodi EmployeeController.
         */
        Route::middleware([
            'module.view:employees',
        ])
            ->group(function (): void {

                /*
                 * Popis zaposlenika.
                 */
                Route::get(
                    '/employees',
                    [
                        EmployeeController::class,
                        'index',
                    ]
                )->name('api.v1.employees.index');

                /*
                 * Pregled jednog zaposlenika.
                 */
                Route::get(
                    '/employees/{employee}',
                    [
                        EmployeeController::class,
                        'show',
                    ]
                )
                    ->whereNumber('employee')
                    ->name('api.v1.employees.show');
            });
    });
