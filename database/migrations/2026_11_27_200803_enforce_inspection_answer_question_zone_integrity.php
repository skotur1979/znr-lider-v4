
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
         * Provjera integriteta prije promjene strukture.
         *
         * Svaki odgovor mora referencirati pitanje
         * koje pripada istoj 5S zoni.
         */
        $invalidLinks = DB::table('inspection_answers as a')
            ->leftJoin(
                'inspection_questions as q',
                'q.id',
                '=',
                'a.inspection_question_id'
            )
            ->whereRaw(
                'q.id IS NULL OR '
                . 'a.inspection_zone_id <> q.inspection_zone_id'
            )
            ->exists();

        if ($invalidLinks) {
            throw new \RuntimeException(
                'Migracija prekinuta: postoje 5S odgovori '
                . 'povezani s pitanjima iz druge zone.'
            );
        }

        /*
         * Jedinstveni par na roditeljskoj tablici.
         *
         * ID pitanja već je jedinstven, ali ovaj indeks
         * omogućuje eksplicitnu složenu FK referencu.
         */
        Schema::table(
            'inspection_questions',
            function (Blueprint $table): void {
                $table->unique(
                    [
                        'inspection_zone_id',
                        'id',
                    ],
                    'inspection_questions_zone_id_unique'
                );
            }
        );

        /*
         * Odgovor mora pripadati pitanju iz iste zone.
         *
         * Postojeći pojedinačni FK ostaju nepromijenjeni.
         */
        Schema::table(
            'inspection_answers',
            function (Blueprint $table): void {
                $table->foreign(
                    [
                        'inspection_zone_id',
                        'inspection_question_id',
                    ],
                    'inspection_answers_zone_question_fk'
                    )
                    ->references([
                        'inspection_zone_id',
                        'id',
                    ])
                    ->on('inspection_questions')
                    ->onDelete('cascade')
                    ->onUpdate('restrict');
            }
        );
    }

    public function down(): void
    {
        /*
         * Prvo uklanjamo složeni strani ključ.
         */
        Schema::table(
            'inspection_answers',
            function (Blueprint $table): void {
                $table->foreign(
                    [
                        'inspection_zone_id',
                        'inspection_question_id',
                    ],
                    'inspection_answers_zone_question_fk'
                )
                    ->references([
                        'inspection_zone_id',
                        'id',
                    ])
                    ->on('inspection_questions')
                    ->onDelete('cascade')
                    ->onUpdate('restrict');
            }
        );

    }
};
