
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * Provjera postojećih odgovora.
         * Ako postoje duplikati, migracija se prekida
         * prije bilo kakve izmjene strukture tablice.
         */
        $duplicates = DB::table('inspection_answers')
            ->select(
                'inspection_zone_id',
                'inspection_question_id'
            )
            ->groupBy(
                'inspection_zone_id',
                'inspection_question_id'
            )
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicates) {
            throw new \RuntimeException(
                'Migracija prekinuta: postoje duplicirani '
                . '5S odgovori za isto pitanje unutar zone.'
            );
        }

        Schema::table('inspection_answers', function (Blueprint $table): void {
            $table->unique(
                [
                    'inspection_zone_id',
                    'inspection_question_id',
                ],
                'inspection_answers_zone_question_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('inspection_answers', function (Blueprint $table): void {
            $table->dropUnique(
                'inspection_answers_zone_question_unique'
            );
        });
    }
};
