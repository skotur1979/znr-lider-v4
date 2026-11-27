<?php

use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\MachineController;
use App\Http\Controllers\Api\V1\ObservationController;
use App\Http\Controllers\Api\V1\FireController;
use App\Http\Controllers\Api\V1\MiscellaneousController;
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
         * API - prijavljeni korisnik.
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
         * Employees API - read-only.
         */
        Route::middleware([
            'module.view:employees',
        ])
            ->group(function (): void {

                Route::get(
                    '/employees',
                    [
                        EmployeeController::class,
                        'index',
                    ]
                )->name('api.v1.employees.index');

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

        /*
         * Machines API - read-only.
         */
        Route::middleware([
            'module.view:machines',
        ])
            ->group(function (): void {

                Route::get(
                    '/machines',
                    [
                        MachineController::class,
                        'index',
                    ]
                )->name('api.v1.machines.index');

                Route::get(
                    '/machines/{machine}',
                    [
                        MachineController::class,
                        'show',
                    ]
                )
                    ->whereNumber('machine')
                    ->name('api.v1.machines.show');
            });

        /*
         * Observations API - read-only.
         */
        Route::middleware([
            'module.view:observations',
        ])
            ->group(function (): void {

                Route::get(
                    '/observations',
                    [
                        ObservationController::class,
                        'index',
                    ]
                )->name('api.v1.observations.index');

                Route::get(
                    '/observations/{observation}',
                    [
                        ObservationController::class,
                        'show',
                    ]
                )
                    ->whereNumber('observation')
                    ->name('api.v1.observations.show');
            });

        /*
         * Fires API - read-only.
         */
        Route::middleware([
            'module.view:fires',
        ])
            ->group(function (): void {

                Route::get(
                    '/fires',
                    [
                        FireController::class,
                        'index',
                    ]
                )->name('api.v1.fires.index');

                Route::get(
                    '/fires/{fire}',
                    [
                        FireController::class,
                        'show',
                    ]
                )
                    ->whereNumber('fire')
                    ->name('api.v1.fires.show');
            });

        /*
         * Miscellaneous API - read-only.
         */
        Route::middleware([
            'module.view:miscellaneous',
        ])
            ->group(function (): void {

                Route::get(
                    '/miscellaneous',
                    [
                        MiscellaneousController::class,
                        'index',
                    ]
                )->name('api.v1.miscellaneous.index');

                Route::get(
                    '/miscellaneous/{miscellaneous}',
                    [
                        MiscellaneousController::class,
                        'show',
                    ]
                )
                    ->whereNumber('miscellaneous')
                    ->name('api.v1.miscellaneous.show');
            });
    });
