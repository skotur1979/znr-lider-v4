<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
    |--------------------------------------------------------------------------
    | Konfiguracija relacijskih tablica
    |--------------------------------------------------------------------------
    */

    private const DEFINITIONS = [
        [
            'table' => 'work_location_fires',
            'source' => 'fires',
            'index' => 'wl_fires',
            'single_location' => true,
        ],
        [
            'table' => 'work_location_chemicals',
            'source' => 'chemicals',
            'index' => 'wl_chemicals',
            'single_location' => false,
        ],
        [
            'table' => 'work_location_first_aid_kits',
            'source' => 'first_aid_kits',
            'index' => 'wl_first_aid',
            'single_location' => true,
        ],
        [
            'table' => 'work_location_miscellaneous',
            'source' => 'miscellaneouses',
            'index' => 'wl_misc',
            'single_location' => false,
        ],
        [
            'table' => 'work_location_documentation_items',
            'source' => 'documentation_items',
            'index' => 'wl_docs',
            'single_location' => false,
        ],
    ];

    public function up(): void
    {
        foreach (self::DEFINITIONS as $definition) {

            Schema::create(
                $definition['table'],
                function (Blueprint $table) use (
                    $definition
                ): void {

                    $table->id();

                    $table->foreignId('work_location_id')
                        ->constrained('work_locations')
                        ->cascadeOnDelete();

                    $table->foreignId('resource_id')
                        ->nullable()
                        ->constrained($definition['source'])
                        ->nullOnDelete();

                    /*
                     * Povijesni identifikator i naziv
                     * matičnog resursa.
                     */

                    $table->unsignedBigInteger(
                        'resource_id_snapshot'
                    );

                    $table->string('resource_name');

                    /*
                     * Razdoblje dodjele.
                     */

                    $table->dateTime('assigned_at');

                    $table->dateTime('ended_at')
                        ->nullable();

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
                     * Generirani stupac za sprječavanje
                     * dvostrukih aktivnih dodjela.
                     */

                    $table->unsignedTinyInteger('active_marker')
                        ->nullable()
                        ->virtualAs(
                            'CASE WHEN ended_at IS NULL THEN 1 ELSE NULL END'
                        );

                    $table->timestamps();

                    /*
                     * Fizički resursi mogu biti aktivno
                     * dodijeljeni samo jednoj lokaciji.
                     *
                     * Ostali resursi mogu biti dodijeljeni
                     * na više različitih lokacija.
                     */

                    $uniqueColumns =
                        $definition['single_location']
                            ? [
                                'resource_id',
                                'active_marker',
                            ]
                            : [
                                'work_location_id',
                                'resource_id',
                                'active_marker',
                            ];

                    $table->unique(
                        $uniqueColumns,
                        $definition['index'] . '_unique_active'
                    );

                    $table->index(
                        [
                            'work_location_id',
                            'ended_at',
                        ],
                        $definition['index'] . '_location_ended'
                    );

                    $table->index(
                        [
                            'resource_id',
                            'assigned_at',
                        ],
                        $definition['index'] . '_history'
                    );
                }
            );
        }
    }

    public function down(): void
    {
        foreach (
            array_reverse(self::DEFINITIONS)
            as $definition
        ) {
            Schema::dropIfExists(
                $definition['table']
            );
        }
    }
};
