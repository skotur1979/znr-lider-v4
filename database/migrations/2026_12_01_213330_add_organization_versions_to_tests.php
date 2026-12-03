<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * TESTOVI
         *
         * source_test_id:
         * veza organizacijske kopije s globalnim testom.
         *
         * is_archived:
         * arhiviranje bez brisanja povijesti.
         */
        Schema::table('tests', function (Blueprint $table): void {
            $table->foreignId('source_test_id')
                ->nullable()
                ->after('user_id')
                ->constrained('tests')
                ->restrictOnDelete();

            $table->boolean('is_archived')
                ->default(false)
                ->after('source_test_id');

            $table->unique(
                ['user_id', 'source_test_id'],
                'tests_owner_source_unique'
            );
        });

        /*
         * PITANJA
         *
         * Povezivanje kopiranog pitanja s originalom.
         * Mogućnost deaktivacije bez brisanja.
         */
        Schema::table('questions', function (Blueprint $table): void {
            $table->foreignId('source_question_id')
                ->nullable()
                ->after('test_id')
                ->constrained('questions')
                ->restrictOnDelete();

            $table->boolean('is_active')
                ->default(true)
                ->after('source_question_id');

            $table->unique(
                ['test_id', 'source_question_id'],
                'questions_test_source_unique'
            );
        });

        /*
         * ODGOVORI
         *
         * Povezivanje kopiranog odgovora s originalom.
         * Mogućnost deaktivacije bez brisanja.
         */
        Schema::table('answers', function (Blueprint $table): void {
            $table->foreignId('source_answer_id')
                ->nullable()
                ->after('question_id')
                ->constrained('answers')
                ->restrictOnDelete();

            $table->boolean('is_active')
                ->default(true)
                ->after('source_answer_id');

            $table->unique(
                ['question_id', 'source_answer_id'],
                'answers_question_source_unique'
            );
        });

        /*
         * SKRIVANJE GLOBALNIH TESTOVA
         *
         * Organizacija može sakriti globalni test
         * bez izmjene ili brisanja originala.
         */
        Schema::create(
            'organization_hidden_tests',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('organization_user_id')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->foreignId('test_id')
                    ->constrained('tests')
                    ->restrictOnDelete();

                $table->timestamps();

                $table->unique(
                    ['organization_user_id', 'test_id'],
                    'org_hidden_tests_unique'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_hidden_tests');

        Schema::table('answers', function (Blueprint $table): void {
            $table->dropUnique('answers_question_source_unique');
            $table->dropConstrainedForeignId('source_answer_id');
            $table->dropColumn('is_active');
        });

        Schema::table('questions', function (Blueprint $table): void {
            $table->dropUnique('questions_test_source_unique');
            $table->dropConstrainedForeignId('source_question_id');
            $table->dropColumn('is_active');
        });

        Schema::table('tests', function (Blueprint $table): void {
            $table->dropUnique('tests_owner_source_unique');
            $table->dropConstrainedForeignId('source_test_id');
            $table->dropColumn('is_archived');
        });
    }
};
