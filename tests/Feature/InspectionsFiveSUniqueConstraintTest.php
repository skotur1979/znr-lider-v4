<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Exercise the actual production 5S UNIQUE-index migration.
 * Safety: writes are allowed ONLY in testing + SQLite :memory:.
 */
class InspectionsFiveSUniqueConstraintTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                '5S integrity tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Schema::dropIfExists('inspection_answers');

        Schema::create('inspection_answers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inspection_zone_id');
            $table->unsignedBigInteger('inspection_question_id');
            $table->integer('score')->nullable();
            $table->timestamps();
        });
    }

    private function migration(): object
    {
        // Load the real migration: no duplicated index definition in tests.
        return require database_path(
            'migrations/2026_11_27_195440_add_unique_zone_question_to_inspection_answers.php'
        );
    }

    public function test_duplicate_answer_for_same_zone_and_question_is_rejected(): void
    {
        $this->migration()->up();

        DB::table('inspection_answers')->insert([
            'inspection_zone_id' => 10,
            'inspection_question_id' => 100,
            'score' => 3,
        ]);

        try {
            DB::table('inspection_answers')->insert([
                'inspection_zone_id' => 10,
                'inspection_question_id' => 100,
                'score' => 5,
            ]);
            $this->fail('Database accepted a duplicate 5S answer.');
        } catch (QueryException $exception) {
            $this->assertSame(
                1,
                DB::table('inspection_answers')->count()
            );
        }
    }

    public function test_distinct_questions_in_same_zone_are_allowed(): void
    {
        $this->migration()->up();

        DB::table('inspection_answers')->insert([
            ['inspection_zone_id' => 10, 'inspection_question_id' => 100, 'score' => 3],
            ['inspection_zone_id' => 10, 'inspection_question_id' => 101, 'score' => 4],
        ]);

        $this->assertSame(2, DB::table('inspection_answers')->count());
    }

    public function test_migration_refuses_existing_duplicates_without_deleting_them(): void
    {
        DB::table('inspection_answers')->insert([
            ['inspection_zone_id' => 10, 'inspection_question_id' => 100, 'score' => 3],
            ['inspection_zone_id' => 10, 'inspection_question_id' => 100, 'score' => 4],
        ]);

        try {
            $this->migration()->up();
            $this->fail('Migration did not reject pre-existing duplicate 5S answers.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('duplicirani', $exception->getMessage());
            $this->assertSame(2, DB::table('inspection_answers')->count());
        }
    }
}
