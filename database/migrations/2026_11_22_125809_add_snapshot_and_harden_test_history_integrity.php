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
         * Snapshot testa čuva stanje testa u trenutku
         * kada je kandidat predao odgovore.
         *
         * Time kasnije uređivanje testa, pitanja ili
         * odgovora ne mijenja povijesni rezultat.
         */
        Schema::table(
            'test_attempts',
            function (Blueprint $table): void {
                $table
                    ->json('test_snapshot')
                    ->nullable()
                    ->after('prolaz');
            }
        );

        /*
         * Backfill postojećih pokušaja.
         *
         * Za legacy pokušaje ne možemo rekonstruirati
         * eventualne još starije verzije testa.
         *
         * Zato spremamo trenutno raspoloživo stanje
         * i od ovog trenutka ga zamrzavamo.
         */
        DB::table('test_attempts')
            ->orderBy('id')
            ->chunkById(
                100,
                function ($attempts): void {
                    foreach ($attempts as $attempt) {
                        $test = DB::table('tests')
                            ->where(
                                'id',
                                $attempt->test_id
                            )
                            ->first();

                        if (! $test) {
                            continue;
                        }

                        $selectedAnswers = DB::table(
                            'attempt_answers'
                        )
                            ->where(
                                'test_attempt_id',
                                $attempt->id
                            )
                            ->get([
                                'question_id',
                                'answer_id',
                            ])
                            ->groupBy(
                                fn ($row) =>
                                    (int) $row->question_id
                            );

                        $questions = DB::table('questions')
                            ->where(
                                'test_id',
                                $test->id
                            )
                            ->orderBy('id')
                            ->get();

                        $snapshotQuestions = [];

                        foreach ($questions as $question) {
                            $selectedIds = collect(
                                $selectedAnswers->get(
                                    (int) $question->id,
                                    collect()
                                )
                            )
                                ->pluck('answer_id')
                                ->map(
                                    fn ($id): int =>
                                        (int) $id
                                )
                                ->all();

                            $answers = DB::table('answers')
                                ->where(
                                    'question_id',
                                    $question->id
                                )
                                ->orderBy('id')
                                ->get();

                            $snapshotAnswers = [];

                            foreach ($answers as $answer) {
                                $snapshotAnswers[] = [
                                    'id' =>
                                        (int) $answer->id,

                                    'tekst' =>
                                        $answer->tekst,

                                    'slika_path' =>
                                        $answer->slika_path,

                                    'is_correct' =>
                                        (bool) $answer->is_correct,

                                    'selected' =>
                                        in_array(
                                            (int) $answer->id,
                                            $selectedIds,
                                            true
                                        ),
                                ];
                            }

                            $snapshotQuestions[] = [
                                'id' =>
                                    (int) $question->id,

                                'tekst' =>
                                    $question->tekst,

                                'slika_path' =>
                                    $question->slika_path,

                                'visestruki_odgovori' =>
                                    (bool) $question
                                        ->visestruki_odgovori,

                                'answers' =>
                                    $snapshotAnswers,
                            ];
                        }

                        $snapshot = [
                            'schema_version' => 1,

                            'test' => [
                                'id' =>
                                    (int) $test->id,

                                'naziv' =>
                                    $test->naziv,

                                'sifra' =>
                                    $test->sifra,

                                'opis' =>
                                    $test->opis,

                                'minimalni_prolaz' =>
                                    (int) $test
                                        ->minimalni_prolaz,
                            ],

                            'questions' =>
                                $snapshotQuestions,
                        ];

                        DB::table('test_attempts')
                            ->where(
                                'id',
                                $attempt->id
                            )
                            ->update([
                                'test_snapshot' =>
                                    json_encode(
                                        $snapshot,
                                        JSON_UNESCAPED_UNICODE
                                        | JSON_UNESCAPED_SLASHES
                                        | JSON_THROW_ON_ERROR
                                    ),
                            ]);
                    }
                }
            );

        /*
         * Jedan isti odgovor ne smije biti dvaput
         * spremljen za isto pitanje istog pokušaja.
         *
         * Prethodni audit je potvrdio da trenutno
         * nema duplikata pa unique možemo sigurno dodati.
         */
        Schema::table(
            'attempt_answers',
            function (Blueprint $table): void {
                $table->unique(
                    [
                        'test_attempt_id',
                        'question_id',
                        'answer_id',
                    ],
                    'attempt_answers_attempt_question_answer_unique'
                );
            }
        );

        /*
         * Povijesni TestAttempt ne smije nestati
         * automatskim brisanjem Testa.
         *
         * CASCADE mijenjamo u RESTRICT.
         */
        Schema::table(
            'test_attempts',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'test_attempts_test_id_foreign'
                );
            }
        );

        Schema::table(
            'test_attempts',
            function (Blueprint $table): void {
                $table->foreign('test_id')
                    ->references('id')
                    ->on('tests')
                    ->restrictOnDelete();
            }
        );

        /*
         * Odabrani odgovori su dio povijesnog zapisa.
         *
         * Brisanje pitanja ili odgovora koji je već
         * korišten u rezultatu ne smije automatski
         * izbrisati attempt_answers.
         */
        Schema::table(
            'attempt_answers',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'attempt_answers_question_id_foreign'
                );

                $table->dropForeign(
                    'attempt_answers_answer_id_foreign'
                );
            }
        );

        Schema::table(
            'attempt_answers',
            function (Blueprint $table): void {
                $table->foreign('question_id')
                    ->references('id')
                    ->on('questions')
                    ->restrictOnDelete();

                $table->foreign('answer_id')
                    ->references('id')
                    ->on('answers')
                    ->restrictOnDelete();
            }
        );

        /*
         * Organizacijski test ne smije postati
         * globalni test samo zato što je njegov
         * vlasnik hard-deletean.
         *
         * user_id = NULL u ovom modulu ima posebno
         * značenje: GLOBALNI TEST.
         */
        Schema::table(
            'tests',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'tests_user_id_foreign'
                );
            }
        );

        Schema::table(
            'tests',
            function (Blueprint $table): void {
                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->restrictOnDelete();
            }
        );

        /*
         * Korisni indeksi za povijest rezultata.
         */
        Schema::table(
            'test_attempts',
            function (Blueprint $table): void {
                $table->index(
                    [
                        'user_id',
                        'created_at',
                    ],
                    'test_attempts_user_created_idx'
                );

                $table->index(
                    [
                        'test_id',
                        'created_at',
                    ],
                    'test_attempts_test_created_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'test_attempts',
            function (Blueprint $table): void {
                $table->dropIndex(
                    'test_attempts_user_created_idx'
                );

                $table->dropIndex(
                    'test_attempts_test_created_idx'
                );
            }
        );

        /*
         * Vrati tests.user_id na staro ponašanje.
         */
        Schema::table(
            'tests',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'tests_user_id_foreign'
                );
            }
        );

        Schema::table(
            'tests',
            function (Blueprint $table): void {
                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        );

        /*
         * Vrati AttemptAnswer FK ponašanje.
         */
        Schema::table(
            'attempt_answers',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'attempt_answers_question_id_foreign'
                );

                $table->dropForeign(
                    'attempt_answers_answer_id_foreign'
                );
            }
        );

        Schema::table(
            'attempt_answers',
            function (Blueprint $table): void {
                $table->foreign('question_id')
                    ->references('id')
                    ->on('questions')
                    ->cascadeOnDelete();

                $table->foreign('answer_id')
                    ->references('id')
                    ->on('answers')
                    ->cascadeOnDelete();
            }
        );

        /*
         * Vrati TestAttempt FK.
         */
        Schema::table(
            'test_attempts',
            function (Blueprint $table): void {
                $table->dropForeign(
                    'test_attempts_test_id_foreign'
                );
            }
        );

        Schema::table(
            'test_attempts',
            function (Blueprint $table): void {
                $table->foreign('test_id')
                    ->references('id')
                    ->on('tests')
                    ->cascadeOnDelete();
            }
        );

        Schema::table(
            'attempt_answers',
            function (Blueprint $table): void {
                $table->dropUnique(
                    'attempt_answers_attempt_question_answer_unique'
                );
            }
        );

        Schema::table(
            'test_attempts',
            function (Blueprint $table): void {
                $table->dropColumn(
                    'test_snapshot'
                );
            }
        );
    }
};