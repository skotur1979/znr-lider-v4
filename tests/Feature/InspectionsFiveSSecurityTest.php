<?php

namespace Tests\Feature;

use App\Filament\Resources\Inspections\InspectionResource;
use App\Filament\Resources\InspectionZones\InspectionZoneResource;
use App\Filament\Resources\InspectionZones\Pages\EditInspectionZone;
use App\Filament\Resources\InspectionZones\RelationManagers\AnswersRelationManager;
use App\Models\InspectionZone;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Security regression tests for Inspections -> 5S Zones and scoring.
 *
 * SAFETY: Schema is created ONLY on testing + SQLite :memory:.
 * No migrations or fixtures are executed on the application's database.
 */
class InspectionsFiveSSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $viewOnlyA;
    private User $updateOnlyA;
    private User $superAdmin;

    private InspectionZone $zoneA;
    private InspectionZone $zoneB;
    private InspectionZone $legacyZone;

    private int $answerAId;
    private int $answerBId;
    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                '5S security tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        $this->createMinimalSchema();

        // The 5S relation table orders sections with MySQL FIELD(...).
        // Register a compatible function for SQLite-only Livewire tests.
        $pdo = DB::connection()->getPdo();
        if (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction(
                'FIELD',
                static function ($value, ...$options): int {
                    foreach ($options as $index => $option) {
                        if ((string) $value === (string) $option) {
                            return $index + 1;
                        }
                    }

                    return 0;
                },
                -1
            );
        }

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');
        $this->viewOnlyA = $this->newUser('org_user', $this->ownerA, ['view']);
        $this->updateOnlyA = $this->newUser('org_user', $this->ownerA, ['view', 'update']);
        $this->superAdmin = $this->newUser('super_admin');

        $inspectionA = $this->newInspection($this->ownerA->id, '5S-A');
        $inspectionB = $this->newInspection($this->ownerB->id, '5S-B');
        $legacyInspection = $this->newInspection(null, '5S-LEGACY');

        $this->zoneA = $this->newZone($inspectionA, 'A');
        $this->zoneB = $this->newZone($inspectionB, 'B');
        $this->legacyZone = $this->newZone($legacyInspection, 'Legacy');

        $this->answerAId = $this->newAnswer($this->zoneA, 2);
        $this->answerBId = $this->newAnswer($this->zoneB, 4);
        $this->newAnswer($this->legacyZone, 3);

        Filament::setCurrentPanel('admin');
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('inspection_answers');
        Schema::dropIfExists('inspection_questions');
        Schema::dropIfExists('inspection_zones');
        Schema::dropIfExists('inspections');
        Schema::dropIfExists('activity_logs');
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

        Schema::create('inspections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('number');
            $table->string('inspection_type')->default('five_s');
            $table->string('title');
            $table->string('location')->nullable();
            $table->date('performed_at')->nullable();
            $table->string('performed_by')->nullable();
            $table->string('status')->default('draft');
            $table->string('overall_status')->default('ok');
            $table->unsignedInteger('five_s_score')->nullable();
            $table->text('description')->nullable();
            $table->text('conclusion')->nullable();
            $table->json('attachments')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('inspection_zones', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inspection_id');
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->decimal('total_points', 8, 2)->nullable();
            $table->decimal('max_points', 8, 2)->nullable();
            $table->decimal('percentage', 6, 2)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('inspection_questions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inspection_zone_id');
            $table->string('section')->nullable();
            $table->text('question');
            $table->timestamps();
        });

        Schema::create('inspection_answers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inspection_zone_id');
            $table->unsignedBigInteger('inspection_question_id');
            $table->integer('score')->nullable();
            $table->timestamps();
        });

        // The application's activity logger can be invoked when scores are saved.
        Schema::create('activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('module')->nullable();
            $table->string('action')->nullable();
            $table->string('record_type')->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('properties')->nullable();
            $table->string('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });
    }

    private function newUser(
        string $role,
        ?User $parent = null,
        ?array $permissions = null
    ): User {
        $n = ++$this->userSequence;

        $id = DB::table('users')->insertGetId([
            'parent_user_id' => $parent?->id,
            'name' => '5S Security User ' . $n,
            'email' => 'inspections-5s-' . $n . '@example.test',
            'password' => 'unused-in-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['inspections']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode(['inspections' => $permissions]),
        ]);

        return User::query()->findOrFail($id);
    }

    private function newInspection(?int $ownerId, string $number): int
    {
        return DB::table('inspections')->insertGetId([
            'user_id' => $ownerId,
            'number' => $number,
            'inspection_type' => 'five_s',
            'title' => '5S ' . $number,
            'location' => 'Test location',
            'performed_at' => '2026-11-27',
        ]);
    }

    private function newZone(int $inspectionId, string $name): InspectionZone
    {
        $id = DB::table('inspection_zones')->insertGetId([
            'inspection_id' => $inspectionId,
            'name' => $name,
        ]);

        return InspectionZone::query()->findOrFail($id);
    }

    private function newAnswer(InspectionZone $zone, int $score): int
    {
        $questionId = DB::table('inspection_questions')->insertGetId([
            'inspection_zone_id' => $zone->id,
            'section' => 'Sortiranje',
            'question' => 'Test question for zone ' . $zone->id,
        ]);

        return DB::table('inspection_answers')->insertGetId([
            'inspection_zone_id' => $zone->id,
            'inspection_question_id' => $questionId,
            'score' => $score,
        ]);
    }

    private function score(int $answerId): ?int
    {
        return DB::table('inspection_answers')->where('id', $answerId)->value('score');
    }

    public function test_org_admin_sees_only_own_inspection_and_zone(): void
    {
        $this->actingAs($this->ownerA);

        $this->assertEqualsCanonicalizing(
            [$this->zoneA->id],
            InspectionZoneResource::getEloquentQuery()->pluck('id')->all()
        );
        $this->assertFalse(
            InspectionResource::getEloquentQuery()->whereNull('user_id')->exists()
        );
    }

    public function test_subuser_sees_parent_zone_but_not_foreign_or_ownerless_zone(): void
    {
        $this->actingAs($this->viewOnlyA);

        $this->assertTrue(InspectionZoneResource::getEloquentQuery()->whereKey($this->zoneA->id)->exists());
        $this->assertFalse(InspectionZoneResource::getEloquentQuery()->whereKey($this->zoneB->id)->exists());
        $this->assertFalse(InspectionZoneResource::getEloquentQuery()->whereKey($this->legacyZone->id)->exists());
    }

    public function test_foreign_zone_cannot_be_resolved_through_direct_record_binding(): void
    {
        $this->actingAs($this->ownerA);

        $this->assertTrue(
            InspectionZoneResource::getRecordRouteBindingEloquentQuery()
                ->whereKey($this->zoneA->id)->exists()
        );
        $this->assertFalse(
            InspectionZoneResource::getRecordRouteBindingEloquentQuery()
                ->whereKey($this->zoneB->id)->exists()
        );
    }

    public function test_foreign_zone_is_denied_by_record_authorization(): void
    {
        $this->actingAs($this->ownerA);

        $this->assertFalse(InspectionZoneResource::canView($this->zoneB));
        $this->assertFalse(InspectionZoneResource::canEdit($this->zoneB));
        $this->assertFalse(InspectionZoneResource::canDelete($this->zoneB));
        $this->assertFalse(InspectionZoneResource::canView($this->legacyZone));
    }

    public function test_view_only_subuser_can_view_but_not_edit_or_delete_own_zone(): void
    {
        $this->actingAs($this->viewOnlyA);

        $this->assertTrue(InspectionZoneResource::canView($this->zoneA));
        $this->assertFalse(InspectionZoneResource::canEdit($this->zoneA));
        $this->assertFalse(InspectionZoneResource::canDelete($this->zoneA));
    }

    public function test_update_subuser_may_edit_own_zone_but_not_delete_it(): void
    {
        $this->actingAs($this->updateOnlyA);

        $this->assertTrue(InspectionZoneResource::canEdit($this->zoneA));
        $this->assertFalse(InspectionZoneResource::canDelete($this->zoneA));
        $this->assertFalse(InspectionZoneResource::canEdit($this->zoneB));
    }

    public function test_superadmin_can_access_existing_zones_across_tenants(): void
    {
        $this->actingAs($this->superAdmin);

        $this->assertEqualsCanonicalizing(
            [$this->zoneA->id, $this->zoneB->id, $this->legacyZone->id],
            InspectionZoneResource::getEloquentQuery()->pluck('id')->all()
        );
    }

    public function test_foreign_zone_cannot_be_opened_in_edit_livewire_page(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::test(EditInspectionZone::class, ['record' => $this->zoneB->getKey()])
            ->assertNotFound();
    }

    public function test_update_user_can_change_score_of_own_zone(): void
    {
        $this->actingAs($this->updateOnlyA);

        Livewire::test(AnswersRelationManager::class, [
            'ownerRecord' => $this->zoneA,
            'pageClass' => EditInspectionZone::class,
        ])->call('setScore', ['id' => $this->answerAId, 'score' => 5]);

        $this->assertSame(5, $this->score($this->answerAId));
        $this->assertSame(4, $this->score($this->answerBId));
    }

    public function test_score_event_cannot_change_an_answer_from_another_zone(): void
    {
        $this->actingAs($this->updateOnlyA);

        Livewire::test(AnswersRelationManager::class, [
            'ownerRecord' => $this->zoneA,
            'pageClass' => EditInspectionZone::class,
        ])->call('setScore', ['id' => $this->answerBId, 'score' => 0]);

        $this->assertSame(4, $this->score($this->answerBId));
    }

    public function test_forged_foreign_zone_livewire_owner_cannot_change_score(): void
    {
        $this->actingAs($this->updateOnlyA);

        // Even when a client supplies a different ownerRecord directly to
        // the Livewire component, authorization must check the actual zone.
        Livewire::test(AnswersRelationManager::class, [
            'ownerRecord' => $this->zoneB,
            'pageClass' => EditInspectionZone::class,
        ])->call('setScore', ['id' => $this->answerBId, 'score' => 0])
            ->assertForbidden();

        $this->assertSame(4, $this->score($this->answerBId));
    }

    public function test_invalid_scores_are_rejected_without_changing_answer(): void
    {
        $this->actingAs($this->updateOnlyA);

        foreach (['abc', -1, 6, 2.5, '2.5', null, true] as $invalidScore) {
            Livewire::test(AnswersRelationManager::class, [
                'ownerRecord' => $this->zoneA,
                'pageClass' => EditInspectionZone::class,
            ])->call('setScore', ['id' => $this->answerAId, 'score' => $invalidScore]);

            $this->assertSame(2, $this->score($this->answerAId));
        }
    }

    public function test_view_only_subuser_cannot_change_score_via_livewire_event(): void
    {
        $this->actingAs($this->viewOnlyA);

        Livewire::test(AnswersRelationManager::class, [
            'ownerRecord' => $this->zoneA,
            'pageClass' => EditInspectionZone::class,
        ])->call('setScore', ['id' => $this->answerAId, 'score' => 5])
            ->assertForbidden();

        $this->assertSame(2, $this->score($this->answerAId));
    }
}
