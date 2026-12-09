<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
        |--------------------------------------------------------------------------
        | Dodjele zaposlenika lokacijama
        |--------------------------------------------------------------------------
        */

        Schema::create(
            'work_location_employees',
            function (Blueprint $table): void {

                $table->id();

                $table->foreignId('work_location_id')
                    ->constrained('work_locations')
                    ->cascadeOnDelete();

                $table->foreignId('employee_id')
                    ->nullable()
                    ->constrained('employees')
                    ->nullOnDelete();

                /*
                 * Podaci za očuvanje povijesti
                 * nakon trajnog brisanja zaposlenika.
                 */

                $table->unsignedBigInteger('employee_id_snapshot');

                $table->string('employee_name');

                /*
                 * Razdoblje dodjele.
                 */

                $table->dateTime('assigned_at');

                $table->dateTime('ended_at')
                    ->nullable();

                /*
                 * Korisnici koji su izvršili dodjelu
                 * i razduživanje.
                 */

                $table->foreignId('assigned_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->foreignId('ended_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->text('notes')
                    ->nullable();

                $table->string('end_reason', 50)
                    ->nullable();

                /*
                 * Aktivna dodjela = 1.
                 * Završena dodjela = NULL.
                 *
                 * Vrijednost automatski izračunava baza.
                 */

                $table->unsignedTinyInteger('active_marker')
                    ->nullable()
                    ->virtualAs(
                        'CASE WHEN ended_at IS NULL THEN 1 ELSE NULL END'
                    );

                $table->timestamps();

                /*
                 * Zaposlenik može biti na više lokacija,
                 * ali samo jednom aktivno na istoj lokaciji.
                 */

                $table->unique(
                    [
                        'work_location_id',
                        'employee_id',
                        'active_marker',
                    ],
                    'wl_employees_unique_active'
                );

                $table->index(
                    [
                        'work_location_id',
                        'ended_at',
                    ],
                    'wl_employees_location_ended'
                );

                $table->index(
                    [
                        'employee_id',
                        'assigned_at',
                    ],
                    'wl_employees_history'
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Dodjele radne opreme lokacijama
        |--------------------------------------------------------------------------
        */

        Schema::create(
            'work_location_machines',
            function (Blueprint $table): void {

                $table->id();

                $table->foreignId('work_location_id')
                    ->constrained('work_locations')
                    ->cascadeOnDelete();

                $table->foreignId('machine_id')
                    ->nullable()
                    ->constrained('machines')
                    ->nullOnDelete();

                /*
                 * Podaci za očuvanje povijesti
                 * nakon trajnog brisanja opreme.
                 */

                $table->unsignedBigInteger('machine_id_snapshot');

                $table->string('machine_name');

                /*
                 * Razdoblje dodjele.
                 */

                $table->dateTime('assigned_at');

                $table->dateTime('ended_at')
                    ->nullable();

                /*
                 * Korisnici koji su izvršili dodjelu
                 * i razduživanje.
                 */

                $table->foreignId('assigned_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->foreignId('ended_by_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->text('notes')
                    ->nullable();

                $table->string('end_reason', 50)
                    ->nullable();

                $table->unsignedTinyInteger('active_marker')
                    ->nullable()
                    ->virtualAs(
                        'CASE WHEN ended_at IS NULL THEN 1 ELSE NULL END'
                    );

                $table->timestamps();

                /*
                 * Radna oprema može imati samo jednu
                 * aktivnu dodjelu, neovisno o lokaciji.
                 */

                $table->unique(
                    [
                        'machine_id',
                        'active_marker',
                    ],
                    'wl_machines_unique_active'
                );

                $table->index(
                    [
                        'work_location_id',
                        'ended_at',
                    ],
                    'wl_machines_location_ended'
                );

                $table->index(
                    [
                        'machine_id',
                        'assigned_at',
                    ],
                    'wl_machines_history'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('work_location_machines');

        Schema::dropIfExists('work_location_employees');
    }
};
