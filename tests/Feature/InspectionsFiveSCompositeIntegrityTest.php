<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Validate the intended 5S composite FK behavior on an isolated SQLite schema.
 *
 * IMPORTANT: This tests the constraint semantics, NOT the production MariaDB
 * ALTER TABLE migration. Verify that migration separately on a disposable
 * MariaDB database with the same version before applying it to real data.
 */
class InspectionsFiveSCompositeIntegrityTest extends TestCase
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
                '5S composite FK tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        // The SQLite connection must enforce foreign keys for these tests.
        DB::statement('PRAGMA foreign_keys = ON');

        Schema::dropIfExists('inspection_answers');
        Schema::dropIfExists('inspection_questions');
        Schema::dropIfExists('inspection_zones');

        Schema::create('inspection_zones', function (Blueprint $table): void {
            $table->id();
        });

        Schema::create('inspection_questions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inspection_zone_id');
            $table->unique(
                ['inspection_zone_id', 'id'],
                'inspection_questions_zone_id_unique'
            );
            $table->foreign('inspection_zone_id')
                ->references('id')->on('inspection_zones')
                ->cascadeOnDelete();
        });

        Schema::create('inspection_answers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inspection_zone_id');
            $table->unsignedBigInteger('inspection_question_id');
            $table->integer('score')->nullable();
            $table->unique(
                ['inspection_zone_id', 'inspection_question_id'],
                'inspection_answers_zone_question_unique'
            );
            $table->foreign('inspection_zone_id')
                ->references('id')->on('inspection_zones')
                ->cascadeOnDelete();
            $table->foreign('inspection_question_id')
                ->references('id')->on('inspection_questions')
                ->cascadeOnDelete();
            $table->foreign(
                ['inspection_zone_id', 'inspection_question_id'],
                'inspection_answers_zone_question_fk'
            )
                ->references(['inspection_zone_id', 'id'])
                ->on('inspection_questions')
                ->onDelete('cascade')
                ->onUpdate('restrict');
        });

        DB::table('inspection_zones')->insert([
            ['id' => 10],
            ['id' => 20],
        ]);
        DB::table('inspection_questions')->insert([
            ['id' => 100, 'inspection_zone_id' => 10],
            ['id' => 200, 'inspection_zone_id' => 20],
        ]);
    }

    public function test_foreign_key_enforcement_is_enabled(): void
    {
        $status = DB::selectOne('PRAGMA foreign_keys');
        $this->assertSame(1, (int) $status->foreign_keys);
    }

    public function test_matching_zone_and_question_is_accepted(): void
    {
        DB::table('inspection_answers')->insert([
            'inspection_zone_id' => 10,
            'inspection_question_id' => 100,
            'score' => 4,
        ]);

        $this->assertSame(1, DB::table('inspection_answers')->count());
    }

    public function test_question_from_another_zone_is_rejected(): void
    {
        try {
            DB::table('inspection_answers')->insert([
                'inspection_zone_id' => 20,
                'inspection_question_id' => 100,
                'score' => 2,
            ]);
            $this->fail('A 5S answer was linked to a question from another zone.');
        } catch (QueryException $exception) {
            $this->assertSame(0, DB::table('inspection_answers')->count());
        }
    }

    public function test_moving_answered_question_to_another_zone_is_rejected(): void
    {
        DB::table('inspection_answers')->insert([
            'inspection_zone_id' => 10,
            'inspection_question_id' => 100,
            'score' => 3,
        ]);

        try {
            DB::table('inspection_questions')->where('id', 100)->update([
                'inspection_zone_id' => 20,
            ]);
            $this->fail('An answered 5S question was moved to a different zone.');
        } catch (QueryException $exception) {
            $this->assertSame(
                10,
                (int) DB::table('inspection_questions')->where('id', 100)->value('inspection_zone_id')
            );
            $this->assertSame(1, DB::table('inspection_answers')->count());
        }
    }

    public function test_deleting_question_cascades_to_its_answer(): void
    {
        DB::table('inspection_answers')->insert([
            'inspection_zone_id' => 10,
            'inspection_question_id' => 100,
            'score' => 5,
        ]);

        DB::table('inspection_questions')->where('id', 100)->delete();

        $this->assertSame(0, DB::table('inspection_answers')->count());
        $this->assertSame(1, DB::table('inspection_questions')->count());
    }

    public function test_deleting_zone_cascades_through_questions_and_answers(): void
    {
        DB::table('inspection_answers')->insert([
            ['inspection_zone_id' => 10, 'inspection_question_id' => 100, 'score' => 5],
            ['inspection_zone_id' => 20, 'inspection_question_id' => 200, 'score' => 4],
        ]);

        DB::table('inspection_zones')->where('id', 10)->delete();

        $this->assertSame([20], DB::table('inspection_zones')->pluck('id')->all());
        $this->assertSame([200], DB::table('inspection_questions')->pluck('id')->all());
        $this->assertSame([200], DB::table('inspection_answers')->pluck('inspection_question_id')->all());
    }
}
