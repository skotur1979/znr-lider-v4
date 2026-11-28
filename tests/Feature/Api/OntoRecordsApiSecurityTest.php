<?php

namespace Tests\Feature\Api;

use App\Models\OntoRecord;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Security and response-contract tests for the read-only ONTO API.
 * These tests must use an isolated SQLite :memory: database.
 */
class OntoRecordsApiSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;

    private int $orgA;
    private int $orgB;
    private int $locationA;
    private int $locationB;
    private int $wasteA;
    private int $wasteB;

    private int $recordA;
    private int $oldRecordA;
    private int $recordB;
    private int $ownerless;
    private int $mixedLinksA;
    private int $deletedRecordA;

    private int $input1;
    private int $output1;
    private int $input2;
    private int $output2;
    private int $deletedEntry;

    private int $userCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Never allow these schema operations outside the test memory database.
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'ONTO API tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        $this->createSchema();

        $this->ownerA = $this->makeUser('org_admin');
        $this->ownerB = $this->makeUser('org_admin');
        $this->memberA = $this->makeUser('org_user', $this->ownerA);
        $this->superAdmin = $this->makeUser('super_admin');

        $this->orgA = $this->insert('waste_organizations', [
            'user_id' => $this->ownerA->id,
            'company_name' => 'Organizacija A',
            'name' => 'Organizacija A',
        ]);
        $this->orgB = $this->insert('waste_organizations', [
            'user_id' => $this->ownerB->id,
            'company_name' => 'TAJNA ORGANIZACIJA B',
            'name' => 'TAJNA ORGANIZACIJA B',
        ]);

        $this->locationA = $this->insert('waste_organization_locations', [
            'waste_organization_id' => $this->orgA,
            'name' => 'Lokacija A',
            'location_name' => 'Lokacija A',
        ]);
        $this->locationB = $this->insert('waste_organization_locations', [
            'waste_organization_id' => $this->orgB,
            'name' => 'TAJNA LOKACIJA B',
            'location_name' => 'TAJNA LOKACIJA B',
        ]);

        $this->wasteA = $this->insert('waste_types', [
            'user_id' => $this->ownerA->id,
            'waste_code' => '150102',
            'name' => 'Plastična ambalaža A',
        ]);
        $this->wasteB = $this->insert('waste_types', [
            'user_id' => $this->ownerB->id,
            'waste_code' => '200121*',
            'name' => 'TAJNI OTPAD B',
        ]);

        $this->recordA = $this->makeRecord($this->ownerA->id, [
            'waste_organization_id' => $this->orgA,
            'waste_organization_location_id' => $this->locationA,
            'waste_type_id' => $this->wasteA,
            'year' => 2026,
            'responsible_person' => 'Ana A',
            'opening_date' => '2026-01-02',
            'current_balance_kg' => 75,
            'notes' => 'Napomena organizacije A',
        ]);
        $this->oldRecordA = $this->makeRecord($this->ownerA->id, [
            'waste_organization_id' => $this->orgA,
            'waste_organization_location_id' => $this->locationA,
            'waste_type_id' => $this->wasteA,
            'year' => 2025,
            'is_closed' => true,
            'closing_date' => '2025-12-31',
            'current_balance_kg' => 12,
            'responsible_person' => 'Stari A',
        ]);
        $this->recordB = $this->makeRecord($this->ownerB->id, [
            'waste_organization_id' => $this->orgB,
            'waste_organization_location_id' => $this->locationB,
            'waste_type_id' => $this->wasteB,
            'year' => 2026,
            'responsible_person' => 'TAJNA OSOBA B',
            'notes' => 'TAJNA NAPOMENA B',
        ]);
        $this->ownerless = $this->makeRecord(null, [
            'year' => 2024,
            'responsible_person' => 'Bez vlasnika',
        ]);

        // Legacy inconsistency: A owns the ONTO record, but linked data belongs to B.
        $this->mixedLinksA = $this->makeRecord($this->ownerA->id, [
            'waste_organization_id' => $this->orgB,
            'waste_organization_location_id' => $this->locationB,
            'waste_type_id' => $this->wasteB,
            'year' => 2024,
            'responsible_person' => 'Pogrešna veza A',
        ]);
        $this->deletedRecordA = $this->makeRecord($this->ownerA->id, [
            'year' => 2023,
            'responsible_person' => 'Obrisani A',
            'deleted_at' => '2026-11-01 10:00:00',
        ]);

        $this->input1 = $this->makeEntry($this->recordA, [
            'entry_no' => 1, 'entry_date' => '2026-01-05',
            'entry_type' => 'input', 'input_kg' => 100,
            'balance_after_kg' => 100, 'method' => 'UVL',
        ]);
        $this->output1 = $this->makeEntry($this->recordA, [
            'entry_no' => 2, 'entry_date' => '2026-01-10',
            'entry_type' => 'output', 'output_kg' => 10,
            'balance_after_kg' => 90, 'method' => 'IP',
            'waste_tracking_form_id' => 8888,
            'note' => 'Predaja otpada',
        ]);
        $this->input2 = $this->makeEntry($this->recordA, [
            'entry_no' => 3, 'entry_date' => '2026-01-10',
            'entry_type' => 'input', 'input_kg' => 20,
            'balance_after_kg' => 110,
        ]);
        $this->output2 = $this->makeEntry($this->recordA, [
            'entry_no' => 4, 'entry_date' => '2026-02-01',
            'entry_type' => 'output', 'output_kg' => 35,
            'balance_after_kg' => 75,
        ]);
        $this->deletedEntry = $this->makeEntry($this->recordA, [
            'entry_no' => 5, 'entry_date' => '2026-02-05',
            'entry_type' => 'input', 'input_kg' => 999,
            'balance_after_kg' => 1074,
            'deleted_at' => '2026-11-01 10:00:00',
        ]);
        $this->makeEntry($this->oldRecordA, [
            'entry_date' => '2025-01-01', 'entry_type' => 'input',
            'input_kg' => 12, 'balance_after_kg' => 12,
        ]);
        $this->makeEntry($this->recordB, [
            'entry_date' => '2026-01-01', 'entry_type' => 'input',
            'input_kg' => 777, 'balance_after_kg' => 777,
            'note' => 'TAJNA STAVKA B',
        ]);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('onto_entries');
        Schema::dropIfExists('onto_records');
        Schema::dropIfExists('waste_organization_locations');
        Schema::dropIfExists('waste_types');
        Schema::dropIfExists('waste_organizations');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('parent_user_id')->nullable();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role');
            $t->boolean('is_admin')->default(false);
            $t->boolean('is_active')->default(true);
            $t->json('quick_actions')->nullable();
            $t->json('module_permissions')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('waste_organizations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('company_name')->nullable();
            $t->string('name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('waste_organization_locations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('waste_organization_id')->nullable();
            $t->string('name')->nullable();
            $t->string('location_name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('waste_types', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('waste_code')->nullable();
            $t->text('name')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('onto_records', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('waste_organization_id')->nullable();
            $t->unsignedBigInteger('waste_organization_location_id')->nullable();
            $t->unsignedBigInteger('waste_type_id')->nullable();
            $t->unsignedSmallInteger('year')->nullable();
            $t->string('responsible_person')->nullable();
            $t->date('opening_date')->nullable();
            $t->date('closing_date')->nullable();
            $t->decimal('current_balance_kg', 12, 2)->default(0);
            $t->boolean('is_closed')->default(false);
            $t->text('notes')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('onto_entries', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('onto_record_id')->nullable();
            $t->unsignedInteger('entry_no')->default(1);
            $t->date('entry_date')->nullable();
            $t->string('entry_type')->nullable();
            $t->decimal('input_kg', 12, 2)->default(0);
            $t->decimal('output_kg', 12, 2)->default(0);
            $t->decimal('balance_after_kg', 12, 2)->default(0);
            $t->string('method')->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('waste_tracking_form_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
    }

    private function makeUser(string $role, ?User $parent = null): User
    {
        $i = ++$this->userCounter;
        $id = $this->insert('users', [
            'parent_user_id' => $parent?->id,
            'name' => 'ONTO API user '.$i,
            'email' => 'onto-api-'.$i.'@example.test',
            'password' => 'unused',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['onto_records']),
            'module_permissions' => null,
        ]);
        return User::query()->findOrFail($id);
    }

    private function makeRecord(?int $ownerId, array $data = []): int
    {
        return $this->insert('onto_records', array_merge([
            'user_id' => $ownerId,
            'waste_organization_id' => null,
            'waste_organization_location_id' => null,
            'waste_type_id' => null,
            'year' => 2026,
            'responsible_person' => null,
            'opening_date' => null,
            'closing_date' => null,
            'current_balance_kg' => 0,
            'is_closed' => false,
            'notes' => null,
            'deleted_at' => null,
        ], $data));
    }

    private function makeEntry(int $ontoRecordId, array $data = []): int
    {
        return $this->insert('onto_entries', array_merge([
            'onto_record_id' => $ontoRecordId,
            'entry_no' => 1,
            'entry_date' => null,
            'entry_type' => 'input',
            'input_kg' => 0,
            'output_kg' => 0,
            'balance_after_kg' => 0,
            'method' => null,
            'note' => null,
            'waste_tracking_form_id' => null,
            'deleted_at' => null,
        ], $data));
    }

    private function insert(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values);
    }

    private function actAs(User $user, array $abilities = ['api:read']): void
    {
        Sanctum::actingAs($user, $abilities);
    }

    private function listUrl(string $query = ''): string
    {
        return '/api/v1/onto-records'.$query;
    }

    private function showUrl(int $id, string $query = ''): string
    {
        return '/api/v1/onto-records/'.$id.$query;
    }

    private function entriesUrl(int $id, string $query = ''): string
    {
        return '/api/v1/onto-records/'.$id.'/entries'.$query;
    }

    public function test_guest_cannot_access_any_onto_route(): void
    {
        $this->getJson($this->listUrl())->assertUnauthorized();
        $this->getJson($this->showUrl($this->recordA))->assertUnauthorized();
        $this->getJson($this->entriesUrl($this->recordA))->assertUnauthorized();
    }

    public function test_token_without_read_ability_is_rejected_on_every_route(): void
    {
        $this->actAs($this->ownerA, []);
        $this->getJson($this->listUrl())->assertForbidden();
        $this->getJson($this->showUrl($this->recordA))->assertForbidden();
        $this->getJson($this->entriesUrl($this->recordA))->assertForbidden();
    }

    public function test_disabled_module_blocks_owner_and_subuser(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['quick_actions' => json_encode([])]);
        $this->actAs($this->ownerA->fresh());
        $this->getJson($this->listUrl())->assertForbidden();

        $this->actAs($this->memberA->fresh());
        $this->getJson($this->entriesUrl($this->recordA))->assertForbidden();
    }

    public function test_inactive_subuser_cannot_read_onto(): void
    {
        DB::table('users')->where('id', $this->memberA->id)
            ->update(['is_active' => false]);
        $this->actAs($this->memberA->fresh());
        $this->getJson($this->listUrl())->assertForbidden();
    }

    public function test_inactive_parent_blocks_subuser(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);
        $this->actAs($this->memberA->fresh());
        $this->getJson($this->entriesUrl($this->recordA))->assertForbidden();
    }

    public function test_non_granular_onto_permissions_follow_existing_policy(): void
    {
        // Unlike waste_tracking_forms, onto_records is not a controlled module.
        $this->assertFalse(User::isControlledModule('onto_records'));
        DB::table('users')->where('id', $this->memberA->id)->update([
            'module_permissions' => json_encode(['onto_records' => []]),
        ]);
        $this->actAs($this->memberA->fresh());
        $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 3);
    }

    public function test_owner_sees_only_own_active_records(): void
    {
        $this->actAs($this->ownerA);
        $response = $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 3);
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($this->recordA, $ids);
        $this->assertContains($this->oldRecordA, $ids);
        $this->assertContains($this->mixedLinksA, $ids);
        $this->assertNotContains($this->recordB, $ids);
        $this->assertNotContains($this->ownerless, $ids);
        $this->assertNotContains($this->deletedRecordA, $ids);
    }

    public function test_second_owner_sees_only_its_own_records(): void
    {
        $this->actAs($this->ownerB);
        $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->recordB);
    }

    public function test_subuser_inherits_organization_owner_scope(): void
    {
        $this->actAs($this->memberA);
        $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 3);
        $this->getJson($this->showUrl($this->recordA))
            ->assertOk()->assertJsonPath('data.id', $this->recordA);
    }

    public function test_foreign_record_is_not_accessible_by_direct_url(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->showUrl($this->recordB))->assertNotFound();
    }

    public function test_foreign_entries_cannot_be_accessed_by_nested_url(): void
    {
        $this->actAs($this->memberA);
        $this->getJson($this->entriesUrl($this->recordB))->assertNotFound();
    }

    public function test_ownerless_record_is_not_visible_to_organization(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->showUrl($this->ownerless))->assertNotFound();
        $this->getJson($this->entriesUrl($this->ownerless))->assertNotFound();
    }

    public function test_soft_deleted_record_is_hidden_with_its_entries(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->showUrl($this->deletedRecordA))->assertNotFound();
        $this->getJson($this->entriesUrl($this->deletedRecordA))->assertNotFound();
    }

    public function test_superadmin_sees_all_non_deleted_onto_records(): void
    {
        $this->actAs($this->superAdmin);
        $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 5);
        $this->getJson($this->showUrl($this->recordB))->assertOk();
        $this->getJson($this->showUrl($this->ownerless))->assertOk();
        $this->getJson($this->showUrl($this->deletedRecordA))->assertNotFound();
    }

    public function test_own_record_returns_expected_dates_names_and_stored_balance(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->showUrl($this->recordA))
            ->assertOk()
            ->assertJsonPath('data.organization_name', 'Organizacija A')
            ->assertJsonPath('data.location_name', 'Lokacija A')
            ->assertJsonPath('data.waste_code', '150102')
            ->assertJsonPath('data.waste_name', 'Plastična ambalaža A')
            ->assertJsonPath('data.opening_date', '2026-01-02')
            ->assertJsonPath('data.current_balance_kg', 75)
            ->assertJsonPath('data.entries_count', 4)
            ->assertJsonPath('data.is_closed', false);
    }

    public function test_foreign_related_records_are_never_exposed_from_owned_legacy_record(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->showUrl($this->mixedLinksA))
            ->assertOk()
            ->assertJsonPath('data.waste_organization_id', null)
            ->assertJsonPath('data.organization_name', null)
            ->assertJsonPath('data.waste_organization_location_id', null)
            ->assertJsonPath('data.location_name', null)
            ->assertJsonPath('data.waste_type_id', null)
            ->assertJsonPath('data.waste_code', null)
            ->assertJsonPath('data.waste_name', null);
    }

    public function test_historical_soft_deleted_waste_type_name_is_retained(): void
    {
        DB::table('waste_types')->where('id', $this->wasteA)
            ->update(['deleted_at' => '2026-11-01 12:00:00']);
        $this->actAs($this->ownerA);
        $this->getJson($this->showUrl($this->recordA))
            ->assertOk()
            ->assertJsonPath('data.waste_code', '150102')
            ->assertJsonPath('data.waste_name', 'Plastična ambalaža A');
    }

    public function test_onto_entries_are_scoped_to_own_record_and_not_soft_deleted(): void
    {
        $this->actAs($this->ownerA);
        $response = $this->getJson($this->entriesUrl($this->recordA))
            ->assertOk()
            ->assertJsonPath('meta.onto_record_id', $this->recordA)
            ->assertJsonPath('meta.total', 4);
        $ids = array_column($response->json('data'), 'id');
        $this->assertNotContains($this->deletedEntry, $ids);
        $this->assertCount(4, $ids);
        $this->assertTrue(collect($response->json('data'))->every(
            fn (array $entry): bool => $entry['onto_record_id'] === $this->recordA
        ));
    }

    public function test_onto_entries_use_same_date_priority_order_as_model(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->entriesUrl($this->recordA))
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->input1)
            ->assertJsonPath('data.1.id', $this->input2)
            ->assertJsonPath('data.2.id', $this->output1)
            ->assertJsonPath('data.3.id', $this->output2);
    }

    public function test_entry_type_filter_is_applied_after_tenant_check(): void
    {
        $this->actAs($this->memberA);
        $this->getJson($this->entriesUrl($this->recordA, '?entry_type=input'))
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->entriesUrl($this->recordA, '?entry_type=output'))
            ->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_entry_date_range_is_inclusive(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->entriesUrl(
            $this->recordA, '?date_from=2026-01-10&date_to=2026-01-10'
        ))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $this->input2)
            ->assertJsonPath('data.1.id', $this->output1);
    }

    public function test_entry_date_range_can_return_empty_results(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->entriesUrl(
            $this->recordA, '?date_from=2027-01-01&date_to=2027-12-31'
        ))->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_entry_resource_returns_actual_quantities_and_balance(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->entriesUrl($this->recordA, '?entry_type=output'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->output1)
            ->assertJsonPath('data.0.output_kg', 10)
            ->assertJsonPath('data.0.input_kg', 0)
            ->assertJsonPath('data.0.balance_after_kg', 90)
            ->assertJsonPath('data.0.note', 'Predaja otpada');
    }

    public function test_record_api_whitelist_excludes_owner_and_internal_fields(): void
    {
        $this->actAs($this->ownerA);
        $data = $this->getJson($this->showUrl($this->recordA))
            ->assertOk()->json('data');
        $this->assertSame([
            'id', 'year', 'waste_organization_id', 'organization_name',
            'waste_organization_location_id', 'location_name',
            'waste_type_id', 'waste_code', 'waste_name',
            'responsible_person', 'opening_date', 'closing_date',
            'current_balance_kg', 'is_closed', 'notes', 'entries_count',
        ], array_keys($data));
        foreach (['user_id', 'deleted_at', 'created_at', 'updated_at', 'trackingForms'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $data);
        }
    }

    public function test_entry_api_whitelist_excludes_linked_tracking_form_id(): void
    {
        $this->actAs($this->ownerA);
        $data = $this->getJson($this->entriesUrl($this->recordA))
            ->assertOk()->json('data.2');
        $this->assertSame([
            'id', 'onto_record_id', 'entry_no', 'entry_date',
            'entry_type', 'input_kg', 'output_kg',
            'balance_after_kg', 'method', 'note',
        ], array_keys($data));
        $this->assertSame($this->output1, $data['id']);
        foreach (['waste_tracking_form_id', 'user_id', 'deleted_at', 'created_at'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $data);
        }
    }

    public function test_search_matches_owned_fields_but_not_foreign_notes(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->listUrl('?search=Ana'))
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($this->listUrl('?search=Napomena%20organizacije'))
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($this->listUrl('?search=TAJNA'))
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_year_and_related_id_filters_are_tenant_scoped(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->listUrl('?year=2026'))
            ->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($this->listUrl('?waste_organization_id='.$this->orgA))
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->listUrl('?waste_organization_location_id='.$this->locationA))
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->listUrl('?waste_type_id='.$this->wasteA))
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->listUrl('?waste_type_id='.$this->wasteB))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->mixedLinksA);
    }

    public function test_status_filter_accepts_explicit_false_and_true(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->listUrl('?is_closed=0'))
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->listUrl('?is_closed=1'))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->oldRecordA);
    }

    public function test_sorting_and_pagination_are_stable(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->listUrl('?sort=year&direction=desc&per_page=1&page=2'))
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $this->oldRecordA);
    }

    public function test_entry_pagination_and_descending_date_are_supported(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->entriesUrl(
            $this->recordA, '?direction=desc&per_page=1&page=1'
        ))
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('data.0.id', $this->output2);
    }

    public function test_forged_owner_filter_does_not_change_tenant_scope(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->listUrl('?user_id='.$this->ownerB->id))
            ->assertOk()->assertJsonPath('meta.total', 3);
        $this->getJson($this->entriesUrl(
            $this->recordA, '?user_id='.$this->ownerB->id
        ))->assertOk()->assertJsonPath('meta.total', 4);
    }

    public function test_invalid_record_query_parameters_are_rejected(): void
    {
        $this->actAs($this->ownerA);
        foreach ([
            ['year=2019', 'year'],
            ['year=2101', 'year'],
            ['waste_type_id=abc', 'waste_type_id'],
            ['waste_organization_id=0', 'waste_organization_id'],
            ['waste_organization_location_id=-1', 'waste_organization_location_id'],
            ['is_closed=maybe', 'is_closed'],
            ['per_page=101', 'per_page'],
            ['page=0', 'page'],
            ['sort=user_id', 'sort'],
            ['direction=sideways', 'direction'],
            ['search='.str_repeat('x', 201), 'search'],
        ] as [$query, $field]) {
            $this->getJson($this->listUrl('?'.$query))
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_invalid_entry_query_parameters_are_rejected(): void
    {
        $this->actAs($this->ownerA);
        foreach ([
            ['entry_type=transfer', 'entry_type'],
            ['date_from=28-11-2026', 'date_from'],
            ['date_to=not-a-date', 'date_to'],
            ['date_from=2026-12-01&date_to=2026-11-01', 'date_to'],
            ['per_page=0', 'per_page'],
            ['per_page=101', 'per_page'],
            ['page=-1', 'page'],
            ['direction=sideways', 'direction'],
        ] as [$query, $field]) {
            $this->getJson($this->entriesUrl($this->recordA, '?'.$query))
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_empty_optional_parameters_use_safe_defaults(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson($this->listUrl('?search=&year=&is_closed=&sort=&direction=&per_page='))
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 25);
        $this->getJson($this->entriesUrl(
            $this->recordA, '?entry_type=&date_from=&date_to=&direction=&per_page='
        ))
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 25);
    }

    public function test_unknown_and_non_numeric_onto_record_id_return_404(): void
    {
        $this->actAs($this->ownerA);
        $this->getJson('/api/v1/onto-records/999999999')->assertNotFound();
        $this->getJson('/api/v1/onto-records/999999999/entries')->assertNotFound();
        $this->getJson('/api/v1/onto-records/not-a-number')->assertNotFound();
        $this->getJson('/api/v1/onto-records/not-a-number/entries')->assertNotFound();
    }

    public function test_write_http_methods_are_not_registered(): void
    {
        $this->actAs($this->ownerA);
        $this->postJson($this->listUrl(), [])->assertMethodNotAllowed();
        $this->patchJson($this->showUrl($this->recordA), [])->assertMethodNotAllowed();
        $this->deleteJson($this->showUrl($this->recordA))->assertMethodNotAllowed();
        $this->postJson($this->entriesUrl($this->recordA), [])->assertMethodNotAllowed();
    }
}
