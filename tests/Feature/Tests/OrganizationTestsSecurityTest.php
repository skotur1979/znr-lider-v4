<?php

namespace Tests\Feature\Tests;

use App\Filament\Resources\Answers\AnswerResource;
use App\Filament\Resources\Answers\Pages\EditAnswer;
use App\Filament\Resources\Questions\QuestionResource;
use App\Filament\Resources\Questions\Pages\EditQuestion;
use App\Filament\Resources\Tests\TestResource;
use App\Filament\Resources\Tests\Pages\EditTest;
use App\Models\Answer;
use App\Models\Question;
use App\Models\Test;
use App\Models\User;
use App\Services\OrganizationTestService;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Livewire\Livewire;
use Tests\TestCase;

class OrganizationTestsSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;
    private Test $globalTest;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Nikada ne pokretati nad razvojnom MySQL bazom.
         * Provjera mora prethoditi svim promjenama sheme.
         */
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'Tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Storage::fake('public');

        $this->createMinimalSchema();

        /*
         * Filament resursi i Livewire stranice
         * koriste admin panel aplikacije.
         */
        Filament::setCurrentPanel(
            Filament::getPanel('admin')
        );

        $this->ownerA = $this->createUser(1, 'org_admin');
        $this->ownerB = $this->createUser(2, 'org_admin');

        $this->memberA = $this->createUser(
            3,
            'org_user',
            1,
            [
                'tests' => ['view', 'update'],
                'questions' => ['view', 'update'],
                'answers' => ['view', 'create', 'update', 'delete'],
            ]
        );

        $this->superAdmin = $this->createUser(
            4,
            'super_admin'
        );

        $this->globalTest = Test::query()->create([
            'user_id' => null,
            'naziv' => 'Globalni kontrolni test',
            'sifra' => 'GLOBAL-CONTROL-001',
            'opis' => 'Sigurnosni test',
            'minimalni_prolaz' => 75,
            'is_archived' => false,
        ]);

        $question = Question::query()->create([
            'test_id' => $this->globalTest->id,
            'tekst' => 'Kontrolno pitanje?',
            'visestruki_odgovori' => false,
            'is_active' => true,
        ]);

        Answer::query()->create([
            'question_id' => $question->id,
            'tekst' => 'Da',
            'is_correct' => true,
            'is_active' => true,
        ]);

        Answer::query()->create([
            'question_id' => $question->id,
            'tekst' => 'Ne',
            'is_correct' => false,
            'is_active' => true,
        ]);
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('organization_hidden_tests');
        Schema::dropIfExists('attempt_answers');
        Schema::dropIfExists('answers');
        Schema::dropIfExists('questions');
        Schema::dropIfExists('tests');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_user_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('quick_actions')->nullable();
            $table->json('module_permissions')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('tests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('source_test_id')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->string('naziv');
            $table->string('sifra')->nullable();
            $table->text('opis')->nullable();
            $table->integer('minimalni_prolaz')->default(75);
            $table->timestamps();

            $table->unique(
                ['user_id', 'source_test_id'],
                'tests_owner_source_unique'
            );
        });

        Schema::create('questions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('test_id');
            $table->unsignedBigInteger('source_question_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('tekst');
            $table->string('slika_path')->nullable();
            $table->boolean('visestruki_odgovori')->default(false);
            $table->timestamps();

            $table->unique(
                ['test_id', 'source_question_id'],
                'questions_test_source_unique'
            );
        });

        Schema::create('answers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('source_answer_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('tekst');
            $table->string('slika_path')->nullable();
            $table->boolean('is_correct')->default(false);
            $table->timestamps();

            $table->unique(
                ['question_id', 'source_answer_id'],
                'answers_question_source_unique'
            );
        });

        Schema::create('attempt_answers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('test_attempt_id');
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('answer_id');
            $table->timestamps();
        });

        Schema::create(
            'organization_hidden_tests',
            function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('organization_user_id');
                $table->unsignedBigInteger('test_id');
                $table->timestamps();

                $table->unique(
                    ['organization_user_id', 'test_id'],
                    'org_hidden_tests_unique'
                );
            }
        );
    }

    private function createUser(
        int $id,
        string $role,
        ?int $parentId = null,
        ?array $permissions = null
    ): User {
        DB::table('users')->insert([
            'id' => $id,
            'parent_user_id' => $parentId,
            'name' => 'Organization test user ' . $id,
            'email' => 'org-test-' . $id . '@example.test',
            'password' => 'unused-in-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode([
                'tests',
                'questions',
                'answers',
            ]),
            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function service(): OrganizationTestService
    {
        return app(OrganizationTestService::class);
    }

    public function test_global_test_is_copied_with_questions_and_answers(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $copy->load('questions.answers');

        $this->assertSame($this->ownerA->id, $copy->user_id);
        $this->assertSame($this->globalTest->id, $copy->source_test_id);
        $this->assertFalse($copy->is_archived);
        $this->assertCount(1, $copy->questions);

        $question = $copy->questions->first();

        $this->assertSame($this->ownerA->id, $question->user_id);
        $this->assertSame(
            $this->globalTest->questions()->first()->id,
            $question->source_question_id
        );

        $this->assertCount(2, $question->answers);
        $this->assertSame(
            1,
            $question->answers->where('is_correct', true)->count()
        );

        foreach ($question->answers as $answer) {
            $this->assertSame($this->ownerA->id, $answer->user_id);
            $this->assertNotNull($answer->source_answer_id);
        }

        $this->assertNull($this->globalTest->fresh()->user_id);
        $this->assertSame(
            2,
            $this->globalTest->questions()->first()->answers()->count()
        );
    }

    public function test_repeated_copy_returns_existing_organization_version(): void
    {
        $first = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $second = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $this->assertSame($first->id, $second->id);

        $this->assertSame(
            1,
            Test::query()
                ->where('user_id', $this->ownerA->id)
                ->where('source_test_id', $this->globalTest->id)
                ->count()
        );
    }

    public function test_two_organizations_receive_independent_versions(): void
    {
        $a = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $b = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerB
        );

        $this->assertNotSame($a->id, $b->id);
        $this->assertNotSame($a->sifra, $b->sifra);

        $aQuestion = $a->questions()->first();
        $bQuestion = $b->questions()->first();

        $aQuestion->update(['tekst' => 'Izmjena organizacije A']);

        $this->assertSame(
            'Kontrolno pitanje?',
            $bQuestion->fresh()->tekst
        );

        $this->assertSame(
            'Kontrolno pitanje?',
            $this->globalTest->questions()->first()->tekst
        );
    }

    public function test_copied_photos_are_separate_from_global_original(): void
    {
        $disk = Storage::disk('public');

        $disk->put('questions/global.png', 'QUESTION-IMAGE');
        $disk->put('answers/global.jpg', 'ANSWER-IMAGE');

        $originalQuestion = $this->globalTest->questions()->first();
        $originalAnswer = $originalQuestion->answers()->first();

        $originalQuestion->update([
            'slika_path' => 'questions/global.png',
        ]);

        $originalAnswer->update([
            'slika_path' => 'answers/global.jpg',
        ]);

        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        )->load('questions.answers');

        $questionPath = $copy->questions->first()->slika_path;
        $answerPath = $copy->questions->first()
            ->answers->first()->slika_path;

        $this->assertNotSame('questions/global.png', $questionPath);
        $this->assertNotSame('answers/global.jpg', $answerPath);

        $this->assertStringStartsWith(
            'questions/organizations/1/',
            $questionPath
        );

        $this->assertStringStartsWith(
            'answers/organizations/1/',
            $answerPath
        );

        $this->assertSame('QUESTION-IMAGE', $disk->get($questionPath));
        $this->assertSame('ANSWER-IMAGE', $disk->get($answerPath));

        $this->assertTrue($disk->exists('questions/global.png'));
        $this->assertTrue($disk->exists('answers/global.jpg'));
    }

    public function test_copy_hides_global_original_only_from_its_organization(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $this->assertFalse(
            $this->service()->managementQuery($this->ownerA)
                ->whereKey($this->globalTest->id)
                ->exists()
        );

        $this->assertTrue(
            $this->service()->managementQuery($this->ownerA)
                ->whereKey($copy->id)
                ->exists()
        );

        $this->assertTrue(
            $this->service()->managementQuery($this->ownerB)
                ->whereKey($this->globalTest->id)
                ->exists()
        );

        $this->assertFalse(
            $this->service()->managementQuery($this->ownerB)
                ->whereKey($copy->id)
                ->exists()
        );
    }

    public function test_hiding_global_test_does_not_affect_other_organization(): void
    {
        $this->service()->hideGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $this->assertFalse(
            $this->service()->availableQuery($this->ownerA)
                ->whereKey($this->globalTest->id)
                ->exists()
        );

        $this->assertTrue(
            $this->service()->availableQuery($this->ownerB)
                ->whereKey($this->globalTest->id)
                ->exists()
        );

        $this->service()->unhideGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $this->assertTrue(
            $this->service()->availableQuery($this->ownerA)
                ->whereKey($this->globalTest->id)
                ->exists()
        );
    }

    public function test_archived_organization_version_cannot_be_solved(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $this->assertTrue(
            $this->service()->canSolve($copy, $this->ownerA)
        );

        $copy->update(['is_archived' => true]);

        $this->assertFalse(
            $this->service()->canSolve($copy->fresh(), $this->ownerA)
        );

        $this->assertTrue(
            $this->service()->canSolve(
                $this->globalTest,
                $this->ownerB
            )
        );
    }

    public function test_subuser_without_update_cannot_create_copy(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'tests' => ['view'],
                    'questions' => ['view'],
                    'answers' => ['view'],
                ]),
            ]);

        $this->expectException(HttpException::class);

        $this->service()->copyGlobal(
            $this->globalTest,
            $this->memberA->fresh(),
            'questions'
        );
    }

    public function test_superadmin_cannot_create_organization_copy(): void
    {
        $this->expectException(HttpException::class);

        $this->service()->copyGlobal(
            $this->globalTest,
            $this->superAdmin
        );
    }

    public function test_global_question_with_organization_copy_cannot_be_deleted(): void
    {
        $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $question = $this->globalTest
            ->questions()
            ->firstOrFail();

        try {
            $question->delete();

            $this->fail(
                'Globalno pitanje s organizacijskom kopijom nije smjelo biti obrisano.'
            );
        } catch (ValidationException $exception) {
            $this->assertDatabaseHas('questions', [
                'id' => $question->id,
            ]);
        }
    }

    public function test_question_with_historical_attempt_cannot_be_deleted(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $question = $copy->questions()->firstOrFail();
        $answer = $question->answers()->firstOrFail();

        DB::table('attempt_answers')->insert([
            'test_attempt_id' => 999,
            'question_id' => $question->id,
            'answer_id' => $answer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $question->delete();

            $this->fail(
                'Pitanje s povijesnim rezultatom nije smjelo biti obrisano.'
            );
        } catch (ValidationException $exception) {
            $this->assertDatabaseHas('questions', [
                'id' => $question->id,
            ]);
        }
    }

    public function test_global_answer_with_organization_copy_cannot_be_deleted(): void
    {
        $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $this->actingAs($this->superAdmin);

        $answer = $this->globalTest
            ->questions()
            ->firstOrFail()
            ->answers()
            ->firstOrFail();

        try {
            $answer->delete();

            $this->fail(
                'Globalni odgovor s organizacijskom kopijom nije smio biti obrisan.'
            );
        } catch (ValidationException $exception) {
            $this->assertDatabaseHas('answers', [
                'id' => $answer->id,
            ]);
        }
    }

    public function test_answer_with_historical_attempt_cannot_be_deleted(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $question = $copy->questions()->firstOrFail();
        $answer = $question->answers()->firstOrFail();

        DB::table('attempt_answers')->insert([
            'test_attempt_id' => 999,
            'question_id' => $question->id,
            'answer_id' => $answer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->ownerA);

        try {
            $answer->delete();

            $this->fail(
                'Odgovor s povijesnim rezultatom nije smio biti obrisan.'
            );
        } catch (ValidationException $exception) {
            $this->assertDatabaseHas('answers', [
                'id' => $answer->id,
            ]);
        }
    }

    public function test_subuser_without_delete_permission_cannot_delete_answer(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $answer = $copy->questions()
            ->firstOrFail()
            ->answers()
            ->firstOrFail();

        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'tests' => ['view', 'update'],
                    'questions' => ['view', 'update'],
                    'answers' => ['view', 'update'],
                ]),
            ]);

        $this->actingAs($this->memberA->fresh());

        try {
            $answer->delete();

            $this->fail(
                'Podkorisnik bez ovlasti brisanja nije smio obrisati odgovor.'
            );
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());

            $this->assertDatabaseHas('answers', [
                'id' => $answer->id,
            ]);
        }
    }

    public function test_subuser_cannot_delete_answer_of_another_organization(): void
    {
        $foreignCopy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerB
        );

        $answer = $foreignCopy
            ->questions()
            ->firstOrFail()
            ->answers()
            ->firstOrFail();

        $this->actingAs($this->memberA);

        try {
            $answer->delete();

            $this->fail(
                'Podkorisnik nije smio obrisati odgovor druge organizacije.'
            );
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());

            $this->assertDatabaseHas('answers', [
                'id' => $answer->id,
            ]);
        }
    }

    public function test_authorized_subuser_can_delete_unused_organization_answer(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $question = $copy->questions()->firstOrFail();
        $answer = $question->answers()->firstOrFail();

        $globalAnswerId = $answer->source_answer_id;

        $this->actingAs($this->memberA);

        $this->assertTrue($answer->delete());

        $this->assertDatabaseMissing('answers', [
            'id' => $answer->id,
        ]);

        $this->assertDatabaseHas('answers', [
            'id' => $globalAnswerId,
        ]);

        $this->assertDatabaseHas('questions', [
            'id' => $question->id,
        ]);
    }


    /*
     * Pomocna metoda za promjenu ovlasti
     * podkorisnika u izoliranoj testnoj bazi.
     */
    private function memberWithPermissions(
        array $permissions
    ): User {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode(
                    $permissions
                ),
            ]);

        return $this->memberA->fresh();
    }

    public function test_filament_test_resource_is_scoped_to_organization(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $this->actingAs($this->ownerA);

        $this->assertTrue(
            TestResource::getEloquentQuery()
                ->whereKey($copy->id)
                ->exists()
        );

        $this->assertFalse(
            TestResource::getEloquentQuery()
                ->whereKey($this->globalTest->id)
                ->exists()
        );

        $this->actingAs($this->ownerB);

        $this->assertTrue(
            TestResource::getEloquentQuery()
                ->whereKey($this->globalTest->id)
                ->exists()
        );

        $this->assertFalse(
            TestResource::getEloquentQuery()
                ->whereKey($copy->id)
                ->exists()
        );

        $this->actingAs($this->superAdmin);

        $this->assertTrue(
            TestResource::getEloquentQuery()
                ->whereKey($this->globalTest->id)
                ->exists()
        );

        $this->assertFalse(
            TestResource::getEloquentQuery()
                ->whereKey($copy->id)
                ->exists()
        );
    }

    public function test_filament_question_and_answer_resources_are_tenant_scoped(): void
    {
        $copyA = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $copyB = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerB
        );

        $questionA = $copyA->questions()->firstOrFail();
        $questionB = $copyB->questions()->firstOrFail();

        $answerA = $questionA->answers()->firstOrFail();
        $answerB = $questionB->answers()->firstOrFail();

        $globalQuestion = $this->globalTest
            ->questions()
            ->firstOrFail();

        $globalAnswer = $globalQuestion
            ->answers()
            ->firstOrFail();

        $this->actingAs($this->ownerA);

        $this->assertTrue(
            QuestionResource::getEloquentQuery()
                ->whereKey($questionA->id)
                ->exists()
        );

        $this->assertFalse(
            QuestionResource::getEloquentQuery()
                ->whereKey($questionB->id)
                ->exists()
        );

        $this->assertFalse(
            QuestionResource::getEloquentQuery()
                ->whereKey($globalQuestion->id)
                ->exists()
        );

        $this->assertTrue(
            AnswerResource::getEloquentQuery()
                ->whereKey($answerA->id)
                ->exists()
        );

        $this->assertFalse(
            AnswerResource::getEloquentQuery()
                ->whereKey($answerB->id)
                ->exists()
        );

        $this->actingAs($this->superAdmin);

        $this->assertTrue(
            QuestionResource::getEloquentQuery()
                ->whereKey($globalQuestion->id)
                ->exists()
        );

        $this->assertTrue(
            AnswerResource::getEloquentQuery()
                ->whereKey($globalAnswer->id)
                ->exists()
        );

        $this->assertFalse(
            QuestionResource::getEloquentQuery()
                ->whereKey($questionA->id)
                ->exists()
        );
    }

    public function test_subuser_can_edit_owned_test_but_cannot_create_or_delete_entire_tests(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $this->actingAs($this->memberA);

        $this->assertTrue(
            TestResource::canEdit($copy)
        );

        $this->assertFalse(
            TestResource::canCreate()
        );

        $this->assertFalse(
            TestResource::canDelete($copy)
        );
    }

    public function test_subuser_without_tests_update_cannot_mount_edit_test(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $member = $this->memberWithPermissions([
            'tests' => ['view'],
            'questions' => ['view'],
            'answers' => ['view'],
        ]);

        Livewire::actingAs($member)
            ->test(EditTest::class, [
                'record' => $copy->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('tests', [
            'id' => $copy->id,
            'naziv' => $copy->naziv,
        ]);
    }

    public function test_subuser_without_questions_update_cannot_mount_edit_question(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $question = $copy->questions()->firstOrFail();

        $member = $this->memberWithPermissions([
            'tests' => ['view', 'update'],
            'questions' => ['view'],
            'answers' => ['view'],
        ]);

        Livewire::actingAs($member)
            ->test(EditQuestion::class, [
                'record' => $question->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('questions', [
            'id' => $question->id,
            'tekst' => $question->tekst,
        ]);
    }

    public function test_subuser_without_answers_update_cannot_mount_edit_answer(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $answer = $copy->questions()
            ->firstOrFail()
            ->answers()
            ->firstOrFail();

        $member = $this->memberWithPermissions([
            'tests' => ['view', 'update'],
            'questions' => ['view', 'update'],
            'answers' => ['view'],
        ]);

        Livewire::actingAs($member)
            ->test(EditAnswer::class, [
                'record' => $answer->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('answers', [
            'id' => $answer->id,
            'tekst' => $answer->tekst,
        ]);
    }

    public function test_foreign_test_question_and_answer_cannot_be_opened_in_edit_pages(): void
    {
        $foreignCopy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerB
        );

        $question = $foreignCopy
            ->questions()
            ->firstOrFail();

        $answer = $question
            ->answers()
            ->firstOrFail();

        Livewire::actingAs($this->memberA)
            ->test(EditTest::class, [
                'record' => $foreignCopy->id,
            ])
            ->assertNotFound();

        Livewire::actingAs($this->memberA)
            ->test(EditQuestion::class, [
                'record' => $question->id,
            ])
            ->assertNotFound();

        Livewire::actingAs($this->memberA)
            ->test(EditAnswer::class, [
                'record' => $answer->id,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('tests', [
            'id' => $foreignCopy->id,
            'user_id' => $this->ownerB->id,
        ]);

        $this->assertDatabaseHas('answers', [
            'id' => $answer->id,
            'user_id' => $this->ownerB->id,
        ]);
    }

    public function test_authorized_subuser_can_save_own_answer_via_livewire(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $answer = $copy->questions()
            ->firstOrFail()
            ->answers()
            ->firstOrFail();

        Livewire::actingAs($this->memberA)
            ->test(EditAnswer::class, [
                'record' => $answer->id,
            ])
            ->fillForm([
                'tekst' => 'Odgovor izmijenjen putem Livewire testa',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('answers', [
            'id' => $answer->id,
            'question_id' => $answer->question_id,
            'user_id' => $this->ownerA->id,
            'tekst' => 'Odgovor izmijenjen putem Livewire testa',
        ]);

        $this->assertDatabaseHas('answers', [
            'id' => $answer->source_answer_id,
            'tekst' => $answer->getOriginal('tekst'),
        ]);
    }


    public function test_revoked_tests_update_blocks_save_on_already_open_edit_test(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        // Korisnik otvara obrazac dok još ima ovlast.
        $page = Livewire::actingAs($this->memberA)
            ->test(EditTest::class, [
                'record' => $copy->id,
            ])
            ->fillForm([
                'naziv' => 'NEDOPUSTENA IZMJENA TESTA',
            ]);

        // Glavni korisnik u međuvremenu oduzima ovlast.
        $this->memberWithPermissions([
            'tests' => ['view'],
            'questions' => ['view', 'update'],
            'answers' => ['view', 'create', 'update', 'delete'],
        ]);

        // Simulacija aktualnih ovlasti u novom zahtjevu.
        auth()->user()?->refresh();

        $this->assertFalse(
            auth()->user()->hasModulePermission(
                'tests',
                'update'
            )
        );

        // Prethodno otvoreni obrazac ne smije spremiti izmjenu.
        $page->call('save')->assertForbidden();

        $this->assertDatabaseHas('tests', [
            'id' => $copy->id,
            'naziv' => $copy->naziv,
        ]);
    }

    public function test_revoked_questions_update_blocks_save_on_already_open_edit_question(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $question = $copy->questions()->firstOrFail();

        $page = Livewire::actingAs($this->memberA)
            ->test(EditQuestion::class, [
                'record' => $question->id,
            ])
            ->fillForm([
                'tekst' => 'NEDOPUSTENA IZMJENA PITANJA',
            ]);

        $this->memberWithPermissions([
            'tests' => ['view', 'update'],
            'questions' => ['view'],
            'answers' => ['view', 'create', 'update', 'delete'],
        ]);

        auth()->user()?->refresh();

        $this->assertFalse(
            auth()->user()->hasModulePermission(
                'questions',
                'update'
            )
        );

        $page->call('save')->assertForbidden();

        $this->assertDatabaseHas('questions', [
            'id' => $question->id,
            'tekst' => $question->tekst,
        ]);
    }

    public function test_revoked_answers_update_blocks_save_on_already_open_edit_answer(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $answer = $copy->questions()
            ->firstOrFail()
            ->answers()
            ->firstOrFail();

        $page = Livewire::actingAs($this->memberA)
            ->test(EditAnswer::class, [
                'record' => $answer->id,
            ])
            ->fillForm([
                'tekst' => 'NEDOPUSTENA IZMJENA ODGOVORA',
            ]);

        $this->memberWithPermissions([
            'tests' => ['view', 'update'],
            'questions' => ['view', 'update'],
            'answers' => ['view', 'create', 'delete'],
        ]);

        auth()->user()?->refresh();

        $this->assertFalse(
            auth()->user()->hasModulePermission(
                'answers',
                'update'
            )
        );

        $page->call('save')->assertForbidden();

        $this->assertDatabaseHas('answers', [
            'id' => $answer->id,
            'tekst' => $answer->tekst,
        ]);
    }

    public function test_forged_test_owner_source_and_archive_status_cannot_be_saved(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        Livewire::actingAs($this->memberA)
            ->test(EditTest::class, [
                'record' => $copy->id,
            ])
            ->fillForm([
                'naziv' => 'Dopustena izmjena naziva',
            ])
            ->set('data.user_id', $this->ownerB->id)
            ->set('data.source_test_id', null)
            ->set('data.is_archived', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('tests', [
            'id' => $copy->id,
            'user_id' => $this->ownerA->id,
            'source_test_id' => $this->globalTest->id,
            'is_archived' => false,
            'naziv' => 'Dopustena izmjena naziva',
        ]);
    }

    public function test_forged_question_parent_owner_and_source_cannot_be_saved(): void
    {
        $own = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $foreign = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerB
        );

        $question = $own->questions()->firstOrFail();

        Livewire::actingAs($this->memberA)
            ->test(EditQuestion::class, [
                'record' => $question->id,
            ])
            ->fillForm([
                'tekst' => 'NEDOPUSTENA IZMJENA PITANJA',
            ])
            ->set('data.test_id', $foreign->id)
            ->set('data.user_id', $this->ownerB->id)
            ->set('data.source_question_id', null)
            ->call('save')
            ->assertHasErrors(['data.test_id']);

        /*
         * Filament mora odbiti tudji test_id.
         * Ni tekst ni vlasnistvo se ne smiju promijeniti.
         */
        $this->assertDatabaseHas('questions', [
            'id' => $question->id,
            'test_id' => $own->id,
            'user_id' => $this->ownerA->id,
            'source_question_id' => $question->source_question_id,
            'tekst' => $question->tekst,
        ]);

        $this->assertDatabaseMissing('questions', [
            'id' => $question->id,
            'tekst' => 'NEDOPUSTENA IZMJENA PITANJA',
        ]);
    }

    public function test_forged_answer_parent_owner_and_source_cannot_be_saved(): void
    {
        $own = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $foreign = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerB
        );

        $answer = $own->questions()
            ->firstOrFail()
            ->answers()
            ->firstOrFail();

        $foreignQuestion = $foreign->questions()
            ->firstOrFail();

        Livewire::actingAs($this->memberA)
            ->test(EditAnswer::class, [
                'record' => $answer->id,
            ])
            ->fillForm([
                'tekst' => 'NEDOPUSTENA IZMJENA ODGOVORA',
            ])
            ->set('data.question_id', $foreignQuestion->id)
            ->set('data.user_id', $this->ownerB->id)
            ->set('data.source_answer_id', null)
            ->call('save')
            ->assertHasErrors(['data.question_id']);

        /*
         * Filament mora odbiti tudje pitanje.
         * Odgovor mora ostati nepromijenjen.
         */
        $this->assertDatabaseHas('answers', [
            'id' => $answer->id,
            'question_id' => $answer->question_id,
            'user_id' => $this->ownerA->id,
            'source_answer_id' => $answer->source_answer_id,
            'tekst' => $answer->tekst,
        ]);

        $this->assertDatabaseMissing('answers', [
            'id' => $answer->id,
            'tekst' => 'NEDOPUSTENA IZMJENA ODGOVORA',
        ]);
    }

    public function test_question_owner_and_source_cannot_be_forged_with_valid_parent(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $question = $copy->questions()->firstOrFail();

        $originalSourceId = $question->source_question_id;

        $this->assertNotNull($originalSourceId);

        Livewire::actingAs($this->memberA)
            ->test(EditQuestion::class, [
                'record' => $question->id,
            ])
            ->fillForm([
                'tekst' => 'Dopustena izmjena pitanja C4',
            ])
            // Test ostaje unutar vlastite organizacije.
            ->set('data.test_id', $copy->id)

            // Pokusaj podmetanja tudjeg vlasnika.
            ->set('data.user_id', $this->ownerB->id)

            // Pokusaj uklanjanja veze s originalom.
            ->set('data.source_question_id', null)

            ->call('save')
            ->assertHasNoErrors();

        /*
         * Tekst se smije promijeniti.
         * Vlasnik, test i izvorni ID moraju ostati isti.
         */
        $this->assertDatabaseHas('questions', [
            'id' => $question->id,
            'test_id' => $copy->id,
            'user_id' => $this->ownerA->id,
            'source_question_id' => $originalSourceId,
            'tekst' => 'Dopustena izmjena pitanja C4',
        ]);

        // Globalni original nije promijenjen.
        $this->assertDatabaseHas('questions', [
            'id' => $originalSourceId,
            'user_id' => null,
            'tekst' => 'Kontrolno pitanje?',
        ]);
    }

    public function test_answer_owner_and_source_cannot_be_forged_with_valid_parent(): void
    {
        $copy = $this->service()->copyGlobal(
            $this->globalTest,
            $this->ownerA
        );

        $question = $copy->questions()->firstOrFail();

        $answer = $question->answers()->firstOrFail();

        $originalSourceId = $answer->source_answer_id;
        $originalText = $answer->tekst;

        $this->assertNotNull($originalSourceId);

        Livewire::actingAs($this->memberA)
            ->test(EditAnswer::class, [
                'record' => $answer->id,
            ])
            ->fillForm([
                'tekst' => 'Dopustena izmjena odgovora C4',
            ])
            // Odgovor ostaje u vlastitom pitanju.
            ->set('data.question_id', $question->id)

            // Pokusaj podmetanja tudjeg vlasnika.
            ->set('data.user_id', $this->ownerB->id)

            // Pokusaj uklanjanja veze s originalom.
            ->set('data.source_answer_id', null)

            ->call('save')
            ->assertHasNoErrors();

        /*
         * Dopuštena promjena teksta prolazi.
         * Sve zaštićene veze moraju ostati nepromijenjene.
         */
        $this->assertDatabaseHas('answers', [
            'id' => $answer->id,
            'question_id' => $question->id,
            'user_id' => $this->ownerA->id,
            'source_answer_id' => $originalSourceId,
            'tekst' => 'Dopustena izmjena odgovora C4',
        ]);

        // Globalni original mora ostati nepromijenjen.
        $this->assertDatabaseHas('answers', [
            'id' => $originalSourceId,
            'user_id' => null,
            'tekst' => $originalText,
        ]);
    }

}
