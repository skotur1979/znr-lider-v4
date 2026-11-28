<?php

use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\MachineController;
use App\Http\Controllers\Api\V1\ObservationController;
use App\Http\Controllers\Api\V1\FireController;
use App\Http\Controllers\Api\V1\MiscellaneousController;
use App\Http\Controllers\Api\V1\KpiController;
use App\Http\Controllers\Api\V1\OntoRecordController;
use App\Http\Controllers\Api\V1\WasteTrackingFormController;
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


            /*
            * KPI API - read-only.
            *
            * Globalne KPI definicije:
            * dostupne organizacijama uz
            * postojeća pravila vidljivosti.
            *
            * Organizacijske vrijednosti:
            * uvijek ograničene ownerId().
            */
            Route::middleware([
                'module.view:kpis',
            ])
                ->group(function (): void {

                    Route::get(
                        '/kpis',
                        [
                            KpiController::class,
                            'index',
                        ]
                    )->name('api.v1.kpis.index');

                    Route::get(
                        '/kpis/{kpi}',
                        [
                            KpiController::class,
                            'show',
                        ]
                    )
                        ->whereNumber('kpi')
                        ->name('api.v1.kpis.show');
                });

            /*
            * ONTO API v1 - read-only.
            *
            * Pristup preko postojećeg modula
            * onto_records i naslijeđenih API zaštita.
            */
            Route::middleware([
                'module.view:onto_records',
            ])
                ->group(function (): void {
                    Route::get(
                        '/onto-records',
                        [
                            OntoRecordController::class,
                            'index',
                        ]
                    )->name('api.v1.onto-records.index');

                    Route::get(
                        '/onto-records/{ontoRecord}',
                        [
                            OntoRecordController::class,
                            'show',
                        ]
                    )
                        ->whereNumber('ontoRecord')
                        ->name('api.v1.onto-records.show');

                    Route::get(
                        '/onto-records/{ontoRecord}/entries',
                        [
                            OntoRecordController::class,
                            'entries',
                        ]
                    )
                        ->whereNumber('ontoRecord')
                        ->name('api.v1.onto-records.entries');
                });

            /*
            * Waste Tracking Forms API v1
            * Read-only, tenant-scoped.
            */
            Route::middleware([
                'module.view:waste_tracking_forms',
            ])
                ->group(function (): void {
                    Route::get(
                        '/waste-tracking-forms',
                        [
                            WasteTrackingFormController::class,
                            'index',
                        ]
                    )->name(
                        'api.v1.waste-tracking-forms.index'
                    );

                    Route::get(
                        '/waste-tracking-forms/{wasteTrackingForm}',
                        [
                            WasteTrackingFormController::class,
                            'show',
                        ]
                    )
                        ->whereNumber('wasteTrackingForm')
                        ->name(
                            'api.v1.waste-tracking-forms.show'
                        );
                });

    });
