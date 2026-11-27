
<?php

use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\MachineController;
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
         * Employees API - samo pregled.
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
         * Machines API - samo pregled.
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
    });
