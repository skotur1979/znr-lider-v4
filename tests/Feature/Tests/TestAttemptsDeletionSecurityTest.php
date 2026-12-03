<?php

namespace Tests\Feature\Tests;

use App\Filament\Resources\TestAttempts\TestAttemptResource;
use App\Filament\Resources\TestAttempts\Pages\ListTestAttempts;
use App\Models\TestAttempt;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class TestAttemptsDeletionSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;

    private TestAttempt $attemptA;
    private TestAttempt $attemptA2;
    private TestAttempt $attemptB;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Nikada ne koristiti razvojni MySQL.
         */
        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'Deletion tests require testing + SQLite :memory:.'
            );
        }

        Storage::fake('local');
        Storage::fake('public');

        $this->createMinimalSchema();

        $this->ownerA = $this->createUser(
            1,
            'org_admin'
        );

        $this->ownerB = $this->createUser(
            2,
            'org_admin'
        );

        $this->memberA = $this->createUser(
            3,
            'org_user',
            1
        );

        $this->superAdmin = $this->createUser(
            4,
            'super_admin'
        );

        $testA = DB::table('tests')->insertGetId([
            'user_id' => $this->ownerA->id,
            'naziv' => 'Organizacija A',
            'sifra' => 'DEL-A',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $testB = DB::table('tests')->insertGetId([
            'user_id' => $this->ownerB->id,
            'naziv' => 'Organizacija B',
            'sifra' => 'DEL-B',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->attemptA = $this->createAttempt(
            $testA,
            $this->ownerA->id,
            'Radnik A1'
        );

        $this->attemptA2 = $this->createAttempt(
            $testA,
            $this->ownerA->id,
            'Radnik A2'
        );

        $this->attemptB = $this->createAttempt(
            $testB,
            $this->ownerB->id,
            'Radnik B'
        );

        DB::table('attempt_answers')->insert([
            'test_attempt_id' => $this->attemptA->id,
            'question_id' => 101,
            'answer_id' => 201,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Filament::setCurrentPanel(
            Filament::getPanel('admin')
        );
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('attempt_answers');
        Schema::dropIfExists('test_attempts');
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
            $table->string('naziv');
            $table->string('sifra');
            $table->timestamps();
        });

        Schema::create('test_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_id')
                ->constrained('tests')
                ->restrictOnDelete();
            $table->foreignId('user_id')
                ->constrained('users');
            $table->string('ime_prezime');
            $table->string('oib')->nullable();
            $table->string('radno_mjesto')->nullable();
            $table->date('datum_rodjenja')->nullable();
            $table->integer('bodovi_osvojeni')->default(0);
            $table->decimal('rezultat', 5, 2)->default(0);
            $table->boolean('prolaz')->default(false);
            $table->text('test_snapshot')->nullable();
            $table->timestamps();
        });

        Schema::create('attempt_answers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_attempt_id')
                ->constrained('test_attempts')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('answer_id');
            $table->timestamps();
        });
    }

    private function createUser(
        int $id,
        string $role,
        ?int $parentId = null
    ): User {
        DB::table('users')->insert([
            'id' => $id,
            'parent_user_id' => $parentId,
            'name' => 'Deletion Test User ' . $id,
            'email' => 'deletion-' . $id . '@example.test',
            'password' => 'unused-in-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode([
            'test_attempts',
        ]),

            // Podkorisniku namjerno dajemo i delete
            // ovlast kako bismo potvrdili zabranu
            // na temelju njegove uloge.
            'module_permissions' => json_encode([
                'test_attempts' => ['view', 'delete'],
            ]),

            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function createAttempt(
        int $testId,
        int $ownerId,
        string $name
    ): TestAttempt {
        $id = DB::table('test_attempts')->insertGetId([
            'test_id' => $testId,
            'user_id' => $ownerId,
            'ime_prezime' => $name,
            'oib' => '12345678901',
            'radno_mjesto' => 'Proizvodnja',
            'bodovi_osvojeni' => 1,
            'rezultat' => 100,
            'prolaz' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return TestAttempt::query()->findOrFail($id);
    }

    public function test_org_admin_can_delete_own_attempt(): void
    {
        $this->actingAs($this->ownerA);

        $this->assertTrue(
            TestAttemptResource::canDelete($this->attemptA)
        );

        Livewire::actingAs($this->ownerA)
            ->test(ListTestAttempts::class)
            ->assertActionVisible(
                TestAction::make('delete')->table($this->attemptA)
            );
    }

    public function test_subuser_cannot_delete_even_with_delete_permission(): void
    {
        $this->actingAs($this->memberA);

        $this->assertFalse(
            TestAttemptResource::canDelete($this->attemptA)
        );

        Livewire::actingAs($this->memberA)
            ->test(ListTestAttempts::class)
            ->assertActionHidden(
                TestAction::make('delete')->table($this->attemptA)
            );

        $this->assertDatabaseHas('test_attempts', [
            'id' => $this->attemptA->id,
        ]);
    }

    public function test_other_organization_cannot_delete_attempt(): void
    {
        $this->actingAs($this->ownerA);

        $this->assertFalse(
            TestAttemptResource::canDelete($this->attemptB)
        );

        $this->assertFalse(
            TestAttemptResource::getEloquentQuery()
                ->whereKey($this->attemptB->id)
                ->exists()
        );

        $this->assertDatabaseHas('test_attempts', [
            'id' => $this->attemptB->id,
            'user_id' => $this->ownerB->id,
        ]);
    }

    public function test_superadmin_cannot_delete_organization_result(): void
    {
        $this->actingAs($this->superAdmin);

        $this->assertFalse(
            TestAttemptResource::canDelete($this->attemptA)
        );
    }

    public function test_bulk_deletion_is_disabled(): void
    {
        $this->actingAs($this->ownerA);

        $this->assertFalse(
            TestAttemptResource::canDeleteAny()
        );
    }

    public function test_deletion_removes_attempt_answers_but_preserves_other_data(): void
    {
        $archivePath =
            'test-attempt-images/organizations/1/'
            . hash('sha256', 'TEST-ARCHIVE')
            . '.png';

        Storage::disk('local')->put(
            $archivePath,
            'TEST-ARCHIVE'
        );

        $this->actingAs($this->ownerA);

        Livewire::actingAs($this->ownerA)
            ->test(ListTestAttempts::class)
            ->callAction(
                TestAction::make('delete')->table($this->attemptA)
            );

        $this->assertDatabaseMissing('test_attempts', [
            'id' => $this->attemptA->id,
        ]);

        $this->assertDatabaseMissing('attempt_answers', [
            'test_attempt_id' => $this->attemptA->id,
        ]);

        $this->assertDatabaseHas('test_attempts', [
            'id' => $this->attemptA2->id,
        ]);

        $this->assertDatabaseHas('test_attempts', [
            'id' => $this->attemptB->id,
        ]);

        $this->assertTrue(
            Storage::disk('local')->exists($archivePath)
        );
    }
}
