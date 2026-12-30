<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'inspection_histories',
            function (Blueprint $table) {
                $table->id();

                /*
                 * Povijesno ispitivanje pripada
                 * radnoj opremi ili ostalom ispitivanju.
                 */
                $table->foreignId('machine_id')
                    ->nullable()
                    ->constrained('machines')
                    ->cascadeOnDelete();

                $table->foreignId('miscellaneous_id')
                    ->nullable()
                    ->constrained('miscellaneouses')
                    ->cascadeOnDelete();

                /*
                 * Podaci prethodnog ispitivanja.
                 *
                 * Datumi su nullable radi kompatibilnosti
                 * s eventualnim starijim zapisima.
                 */
                $table->date('examination_valid_from')
                    ->nullable();

                $table->date('examination_valid_until')
                    ->nullable();

                $table->string('examiner', 256)
                    ->nullable();

                $table->string('report_number', 191)
                    ->nullable();

                $table->text('remark')
                    ->nullable();

                /*
                 * Putanje arhiviranih priloga.
                 * Povijesni prilozi koriste privatni disk.
                 */
                $table->json('pdf')
                    ->nullable();

                /*
                 * Korisnik koji je arhivirao ispitivanje.
                 */
                $table->foreignId('archived_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamps();

                $table->index(
                    ['machine_id', 'created_at'],
                    'inspection_history_machine_created_idx'
                );

                $table->index(
                    ['miscellaneous_id', 'created_at'],
                    'inspection_history_misc_created_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('inspection_histories');
    }
};