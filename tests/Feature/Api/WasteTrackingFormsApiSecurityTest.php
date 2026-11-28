<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Read-only PL-O API: authorization, tenant scope, ONTO links and A-H contract.
 * The test is permitted to change schema ONLY in SQLite :memory: testing.
 */
class WasteTrackingFormsApiSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;

    private int $ontoA;
    private int $ontoOldA;
    private int $ontoB;
    private int $draftA;
    private int $lockedA;
    private int $standaloneA;
    private int $badLinkA;
    private int $deletedA;
    private int $foreignB;
    private int $ownerless;
    private int $userCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'PL-O API tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        $this->createSchema();
        $this->ownerA = $this->makeUser('org_admin');
        $this->ownerB = $this->makeUser('org_admin');
        $this->memberA = $this->makeUser('org_user', $this->ownerA, ['view']);
        $this->superAdmin = $this->makeUser('super_admin');

        $this->ontoA = $this->insert('onto_records', [
            'user_id' => $this->ownerA->id,
            'year' => 2026,
        ]);
        $this->ontoOldA = $this->insert('onto_records', [
            'user_id' => $this->ownerA->id,
            'year' => 2025,
            'deleted_at' => '2026-01-31 10:00:00',
        ]);
        $this->ontoB = $this->insert('onto_records', [
            'user_id' => $this->ownerB->id,
            'year' => 2026,
        ]);

        $this->draftA = $this->makeForm($this->ownerA->id, [
            'onto_record_id' => $this->ontoA,
            'document_number' => 'PL-A-2026-001',
            'form_version' => 'PLO_2026',
            'handover_date' => '2026-11-02',
            'quantity_kg' => 120.50,
            'quantity_m3' => 0.250,
            'status' => 'draft',
            'description' => 'Plastična ambalaža',
            'note' => 'Interna bilješka A',
            'waste_code_manual' => '15 01 02',
            'waste_kind' => 'neopasni',
            'waste_source_types' => json_encode(['proizvodni']),
            'hazard_properties' => json_encode(['HP3']),
            'physical_properties' => json_encode(['kruto']),
            'physical_properties_other' => null,
            'packaging_types' => json_encode(['kontejner']),
            'packaging_other' => null,
            'package_count' => '2',
            'waste_description' => 'Plastična ambalaža A',
            'municipal_origin_note' => 'Iz proizvodnje',
            'sender_person_name' => 'Organizacija A d.o.o.',
            'sender_name' => 'Organizacija A',
            'sender_oib' => '12345678901',
            'sender_nkd_code' => '22.22',
            'sender_address' => 'Adresa pošiljatelja A',
            'sender_contact_person' => 'Kontakt A',
            'sender_contact_data' => 'a@example.test',
            'carrier_name' => 'Prijevoznik A',
            'carrier_oib' => '23456789012',
            'carrier_authorization' => 'PRV-123',
            'carrier_contact_person' => 'Vozač A',
            'carrier_contact_data' => 'kontakt prijevoznik',
            'transport_modes' => json_encode(['cestovni']),
            'carrier_vehicle_registration' => 'ZG-TEST-1',
            'carrier_taken_over_by' => 'Vozač A',
            'carrier_taken_over_at' => '2026-11-02 09:00:00',
            'carrier_delivered_by' => 'Vozač A',
            'receiver_name' => 'Primatelj A',
            'receiver_oib' => '34567890123',
            'receiver_authorization' => 'REC-123',
            'receiver_address' => 'Adresa primatelja A',
            'receiver_contact_person' => 'Kontakt primatelj',
            'receiver_contact_data' => 'r@example.test',
            'receiver_taken_over_by' => 'Radnik R',
            'receiver_weighing_time' => '2026-11-02 12:00:00',
            'receiver_measured_quantity_kg' => 119.25,
            'trader_name' => 'Posrednik A',
            'trader_oib' => '45678901234',
            'trader_authorization' => 'TRD-123',
            'trader_contact_person' => 'Kontakt trgovac',
            'trader_contact_data' => 't@example.test',
            'waste_owner_at_handover' => 'Organizacija A',
            'report_choice' => null,
            'purpose_choice' => 'oporaba',
            'dispatch_point' => 'Pogon A',
            'destination_point' => 'Postrojenje A',
            'quantity_determination_choice' => 'vaganje',
            'handover_datetime' => '2026-11-02 08:15:00',
            'handed_over_by' => 'Radnik A',
            'processor_name' => 'Obrađivač A',
            'processor_oib' => '56789012345',
            'processor_authorization' => 'OBR-123',
            'processing_completed_at' => '2026-11-10',
            'final_processing_method' => 'R3',
            'processor_confirmed_by' => 'Potvrdio A',
            'attachments' => json_encode([
                'private/organization_a/secret_attachment.pdf',
                'private/organization_a/secret_scan.jpg',
            ]),
        ]);

        // Historical document and soft-deleted parent ONTO: still same owner.
        $this->lockedA = $this->makeForm($this->ownerA->id, [
            'onto_record_id' => $this->ontoOldA,
            'document_number' => 'PL-A-2025-001',
            'form_version' => 'PLO_LEGACY',
            'handover_date' => '2025-08-20',
            'quantity_kg' => 85,
            'status' => 'locked',
            'locked_at' => '2025-09-01 11:15:00',
            'report_choice' => 'da',
        ]);
        $this->standaloneA = $this->makeForm($this->ownerA->id, [
            'onto_record_id' => null,
            'document_number' => 'PL-A-2026-002',
            'handover_date' => '2026-01-03',
            'status' => 'draft',
        ]);
        // Intentionally inconsistent legacy relation: own PL-O, foreign ONTO.
        $this->badLinkA = $this->makeForm($this->ownerA->id, [
            'onto_record_id' => $this->ontoB,
            'document_number' => 'PL-A-2026-003',
            'handover_date' => '2026-08-20',
            'status' => 'draft',
        ]);
        $this->deletedA = $this->makeForm($this->ownerA->id, [
            'onto_record_id' => $this->ontoA,
            'document_number' => 'PL-A-DELETED',
            'handover_date' => '2026-11-28',
            'deleted_at' => '2026-11-28 10:00:00',
        ]);
        $this->foreignB = $this->makeForm($this->ownerB->id, [
            'onto_record_id' => $this->ontoB,
            'document_number' => 'ZZZ SECRET PL-O B',
            'handover_date' => '2026-11-03',
            'quantity_kg' => 999,
            'sender_name' => 'TAJNI POŠILJATELJ B',
            'sender_oib' => '99999999999',
            'receiver_name' => 'TAJNI PRIMATELJ B',
            'attachments' => json_encode(['private/organization_b/secret.pdf']),
        ]);
        $this->ownerless = $this->makeForm(null, [
            'onto_record_id' => null,
            'document_number' => 'OWNERLESS PL-O',
            'handover_date' => '2026-05-01',
        ]);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('waste_tracking_forms');
        Schema::dropIfExists('onto_records');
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

        Schema::create('onto_records', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedSmallInteger('year')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('waste_tracking_forms', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('onto_record_id')->nullable();
            $t->string('form_version')->default('PLO_2026');
            $t->string('document_number')->nullable();
            $t->date('handover_date')->nullable();
            $t->decimal('quantity_kg', 12, 2)->default(0);
            $t->string('status')->default('draft');
            $t->text('description')->nullable();
            $t->text('note')->nullable();
            $t->dateTime('locked_at')->nullable();
            $t->string('waste_code_manual')->nullable();
            $t->string('waste_kind')->nullable();
            $t->json('waste_source_types')->nullable();
            $t->json('hazard_properties')->nullable();
            $t->json('physical_properties')->nullable();
            $t->string('physical_properties_other')->nullable();
            $t->json('packaging_types')->nullable();
            $t->string('packaging_other')->nullable();
            $t->string('package_count')->nullable();
            $t->text('waste_description')->nullable();
            $t->text('municipal_origin_note')->nullable();
            foreach ([
                'sender_person_name', 'sender_oib', 'sender_nkd_code',
                'sender_contact_person', 'sender_contact_data',
                'sender_name', 'sender_address',
                'carrier_name', 'carrier_oib', 'carrier_authorization',
                'carrier_contact_person', 'carrier_contact_data',
                'carrier_vehicle_registration', 'carrier_taken_over_by',
                'carrier_delivered_by',
                'receiver_name', 'receiver_oib', 'receiver_authorization',
                'receiver_address', 'receiver_contact_person',
                'receiver_contact_data', 'receiver_taken_over_by',
                'trader_name', 'trader_oib', 'trader_authorization',
                'trader_contact_person', 'trader_contact_data',
                'waste_owner_at_handover', 'report_choice', 'purpose_choice',
                'dispatch_point', 'destination_point',
                'quantity_determination_choice', 'handed_over_by',
                'processor_name', 'processor_oib', 'processor_authorization',
                'final_processing_method', 'processor_confirmed_by',
            ] as $field) {
                $t->string($field)->nullable();
            }
            $t->json('transport_modes')->nullable();
            $t->dateTime('carrier_taken_over_at')->nullable();
            $t->dateTime('receiver_weighing_time')->nullable();
            $t->decimal('receiver_measured_quantity_kg', 12, 2)->nullable();
            $t->decimal('quantity_m3', 12, 3)->nullable();
            $t->dateTime('handover_datetime')->nullable();
            $t->date('processing_completed_at')->nullable();
            $t->json('attachments')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
    }

    private function makeUser(
        string $role,
        ?User $parent = null,
        ?array $permissions = null
    ): User {
        $i = ++$this->userCounter;
        $id = $this->insert('users', [
            'parent_user_id' => $parent?->id,
            'name' => 'PL-O API User '.$i,
            'email' => 'plo-api-'.$i.'@example.test',
            'password' => 'unused-in-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['waste_tracking_forms']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode(['waste_tracking_forms' => $permissions]),
        ]);
        return User::query()->findOrFail($id);
    }

    private function makeForm(?int $ownerId, array $data = []): int
    {
        return $this->insert('waste_tracking_forms', array_merge([
            'user_id' => $ownerId,
            'onto_record_id' => null,
            'form_version' => 'PLO_2026',
            'document_number' => null,
            'handover_date' => null,
            'quantity_kg' => 0,
            'status' => 'draft',
            'description' => null,
            'note' => null,
            'locked_at' => null,
            'deleted_at' => null,
        ], $data));
    }

    private function insert(string $table, array $data): int
    {
        return (int) DB::table($table)->insertGetId($data);
    }

    private function as(User $user, array $abilities = ['api:read']): void
    {
        Sanctum::actingAs($user, $abilities);
    }

    private function updatePermissions(User $user, array $permissions): User
    {
        DB::table('users')->where('id', $user->id)->update([
            'module_permissions' => json_encode([
                'waste_tracking_forms' => $permissions,
            ]),
        ]);
        return $user->fresh();
    }

    private function listUrl(string $query = ''): string
    {
        return '/api/v1/waste-tracking-forms'.$query;
    }

    private function showUrl(int $id, string $query = ''): string
    {
        return '/api/v1/waste-tracking-forms/'.$id.$query;
    }

    public function test_guest_cannot_read_list_or_show(): void
    {
        $this->getJson($this->listUrl())->assertUnauthorized();
        $this->getJson($this->showUrl($this->draftA))->assertUnauthorized();
    }

    public function test_token_without_api_read_ability_is_rejected(): void
    {
        $this->as($this->ownerA, []);
        $this->getJson($this->listUrl())->assertForbidden();
        $this->getJson($this->showUrl($this->draftA))->assertForbidden();
    }

    public function test_granular_view_permission_allows_subuser_to_read(): void
    {
        $this->assertTrue(User::isControlledModule('waste_tracking_forms'));
        $this->as($this->memberA);
        $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 4);
        $this->getJson($this->showUrl($this->draftA))
            ->assertOk()->assertJsonPath('data.id', $this->draftA);
    }

    public function test_subuser_without_view_permission_is_blocked(): void
    {
        $this->as($this->updatePermissions($this->memberA, []));
        $this->getJson($this->listUrl())->assertForbidden();
        $this->getJson($this->showUrl($this->draftA))->assertForbidden();
    }

    public function test_create_only_permission_does_not_grant_read_access(): void
    {
        $this->as($this->updatePermissions($this->memberA, ['create']));
        $this->getJson($this->listUrl())->assertForbidden();
    }

    public function test_update_only_permission_does_not_grant_read_access(): void
    {
        $this->as($this->updatePermissions($this->memberA, ['update']));
        $this->getJson($this->showUrl($this->draftA))->assertForbidden();
    }

    public function test_disabled_module_blocks_owner(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['quick_actions' => json_encode([])]);
        $this->as($this->ownerA->fresh());
        $this->getJson($this->listUrl())->assertForbidden();
    }

    public function test_disabled_parent_module_blocks_subuser(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['quick_actions' => json_encode([])]);
        $this->as($this->memberA->fresh());
        $this->getJson($this->showUrl($this->draftA))->assertForbidden();
    }

    public function test_inactive_subuser_cannot_read(): void
    {
        DB::table('users')->where('id', $this->memberA->id)
            ->update(['is_active' => false]);
        $this->as($this->memberA->fresh());
        $this->getJson($this->listUrl())->assertForbidden();
    }

    public function test_inactive_parent_blocks_subuser(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);
        $this->as($this->memberA->fresh());
        $this->getJson($this->listUrl())->assertForbidden();
    }

    public function test_owner_sees_only_own_active_forms(): void
    {
        $this->as($this->ownerA);
        $response = $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 4);
        $ids = array_column($response->json('data'), 'id');
        foreach ([$this->draftA, $this->lockedA, $this->standaloneA, $this->badLinkA] as $id) {
            $this->assertContains($id, $ids);
        }
        foreach ([$this->deletedA, $this->foreignB, $this->ownerless] as $id) {
            $this->assertNotContains($id, $ids);
        }
    }

    public function test_second_owner_sees_only_its_form(): void
    {
        $this->as($this->ownerB);
        $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->foreignB);
    }

    public function test_subuser_uses_parent_tenant_scope(): void
    {
        $this->as($this->memberA);
        $this->getJson($this->listUrl())->assertJsonPath('meta.total', 4);
        $this->getJson($this->showUrl($this->draftA))->assertOk();
        $this->getJson($this->showUrl($this->foreignB))->assertNotFound();
    }

    public function test_direct_foreign_id_returns_404(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->foreignB))->assertNotFound();
    }

    public function test_ownerless_form_is_hidden_from_organization(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->ownerless))->assertNotFound();
        $this->getJson($this->listUrl())->assertJsonPath('meta.total', 4);
    }

    public function test_soft_deleted_form_is_hidden_even_with_direct_url(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->deletedA))->assertNotFound();
    }

    public function test_superadmin_sees_all_non_deleted_forms(): void
    {
        $this->as($this->superAdmin);
        $this->getJson($this->listUrl())
            ->assertOk()->assertJsonPath('meta.total', 6);
        $this->getJson($this->showUrl($this->foreignB))->assertOk();
        $this->getJson($this->showUrl($this->ownerless))->assertOk();
        $this->getJson($this->showUrl($this->deletedA))->assertNotFound();
    }

    public function test_draft_form_returns_expected_business_data(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->draftA))
            ->assertOk()
            ->assertJsonPath('data.document_number', 'PL-A-2026-001')
            ->assertJsonPath('data.form_version', 'PLO_2026')
            ->assertJsonPath('data.handover_date', '2026-11-02')
            ->assertJsonPath('data.quantity_kg', 120.5)
            ->assertJsonPath('data.waste_code', '15 01 02')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.is_locked', false)
            ->assertJsonPath('data.onto_record_id', $this->ontoA)
            ->assertJsonPath('data.onto_year', 2026);
    }

    public function test_locked_historical_form_returns_status_and_date(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->lockedA))
            ->assertOk()
            ->assertJsonPath('data.status', 'locked')
            ->assertJsonPath('data.is_locked', true)
            ->assertJsonPath('data.locked_at', '2025-09-01 11:15:00')
            ->assertJsonPath('data.handover_date', '2025-08-20')
            ->assertJsonPath('data.form_version', 'PLO_LEGACY')
            ->assertJsonPath('data.sections.F.report_choice', 'da');
    }

    public function test_null_linked_onto_is_not_fabricated(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->standaloneA))
            ->assertOk()
            ->assertJsonPath('data.onto_record_id', null)
            ->assertJsonPath('data.onto_year', null);
    }

    public function test_foreign_onto_reference_is_hidden_on_owned_form(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->badLinkA))
            ->assertOk()
            ->assertJsonPath('data.onto_record_id', null)
            ->assertJsonPath('data.onto_year', null);
        $this->getJson($this->listUrl('?search=PL-A-2026-003'))
            ->assertOk()
            ->assertJsonPath('data.0.onto_record_id', null);
    }

    public function test_soft_deleted_same_owner_onto_remains_historical_link(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->lockedA))
            ->assertOk()
            ->assertJsonPath('data.onto_record_id', $this->ontoOldA)
            ->assertJsonPath('data.onto_year', 2025);
    }

    public function test_detailed_response_includes_all_a_to_h_sections(): void
    {
        $this->as($this->ownerA);
        $sections = $this->getJson($this->showUrl($this->draftA))
            ->assertOk()->json('data.sections');
        $this->assertSame(['A','B','C','D','E','F','G','H'], array_keys($sections));
        $this->assertSame('15 01 02', $sections['A']['waste_code_manual']);
        $this->assertSame('12345678901', $sections['B']['sender_oib']);
        $this->assertSame('PRV-123', $sections['C']['carrier_authorization']);
        $this->assertSame('Primatelj A', $sections['D']['receiver_name']);
        $this->assertSame('Posrednik A', $sections['E']['trader_name']);
        $this->assertSame('oporaba', $sections['F']['purpose_choice']);
        $this->assertSame('R3', $sections['G']['final_processing_method']);
        $this->assertSame('Interna bilješka A', $sections['H']['note']);
    }

    public function test_json_arrays_and_quantity_precision_are_preserved(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->draftA))
            ->assertOk()
            ->assertJsonPath('data.sections.A.waste_source_types.0', 'proizvodni')
            ->assertJsonPath('data.sections.A.hazard_properties.0', 'HP3')
            ->assertJsonPath('data.sections.A.packaging_types.0', 'kontejner')
            ->assertJsonPath('data.sections.C.transport_modes.0', 'cestovni')
            ->assertJsonPath('data.sections.D.receiver_measured_quantity_kg', 119.25)
            ->assertJsonPath('data.sections.F.quantity_m3', 0.25);
    }

    public function test_detailed_response_contains_required_datetime_fields(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->draftA))
            ->assertOk()
            ->assertJsonPath('data.sections.C.carrier_taken_over_at', '2026-11-02 09:00:00')
            ->assertJsonPath('data.sections.D.receiver_weighing_time', '2026-11-02 12:00:00')
            ->assertJsonPath('data.sections.F.handover_datetime', '2026-11-02 08:15:00')
            ->assertJsonPath('data.sections.G.processing_completed_at', '2026-11-10');
    }

    public function test_nullable_quantities_and_dates_remain_null(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl($this->standaloneA))
            ->assertOk()
            ->assertJsonPath('data.sections.F.quantity_m3', null)
            ->assertJsonPath('data.sections.D.receiver_measured_quantity_kg', null)
            ->assertJsonPath('data.sections.G.processing_completed_at', null)
            ->assertJsonPath('data.locked_at', null);
    }

    public function test_only_attachment_count_is_exposed_never_paths_or_urls(): void
    {
        $this->as($this->ownerA);
        $response = $this->getJson($this->showUrl($this->draftA))
            ->assertOk()
            ->assertJsonPath('data.sections.H.attachment_count', 2);
        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringNotContainsString('secret_attachment.pdf', $body);
        $this->assertStringNotContainsString('secret_scan.jpg', $body);
        $this->assertStringNotContainsString('private/organization_a/', $body);
        $this->assertArrayNotHasKey('attachments', $response->json('data.sections.H'));
    }

    public function test_index_response_uses_strict_field_whitelist(): void
    {
        $this->as($this->ownerA);
        $data = $this->getJson($this->listUrl())
            ->assertOk()->json('data.0');
        $this->assertSame([
            'id', 'document_number', 'form_version', 'handover_date',
            'quantity_kg', 'status', 'is_locked', 'locked_at',
            'waste_code', 'waste_kind', 'waste_description',
            'sender_name', 'carrier_name', 'receiver_name',
            'onto_record_id', 'onto_year',
        ], array_keys($data));
        $this->assertArrayNotHasKey('sections', $data);
    }

    public function test_show_response_uses_strict_field_whitelist(): void
    {
        $this->as($this->ownerA);
        $data = $this->getJson($this->showUrl($this->draftA))
            ->assertOk()->json('data');
        $this->assertSame([
            'id', 'document_number', 'form_version', 'handover_date',
            'quantity_kg', 'status', 'is_locked', 'locked_at',
            'waste_code', 'waste_kind', 'waste_description',
            'sender_name', 'carrier_name', 'receiver_name',
            'onto_record_id', 'onto_year', 'sections', 'description',
        ], array_keys($data));
        foreach (['user_id', 'deleted_at', 'created_at', 'attachments', 'outputEntry'] as $private) {
            $this->assertArrayNotHasKey($private, $data);
        }
    }

    public function test_search_matches_owned_business_fields(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?search=Prijevoznik%20A'))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->draftA);
    }

    public function test_search_does_not_reveal_foreign_data(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?search=TAJNI%20PO%C5%A0ILJATELJ%20B'))
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($this->listUrl('?search=ZZZ%20SECRET'))
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_status_filter_uses_exact_value_and_tenant_scope(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?status=draft'))
            ->assertOk()->assertJsonPath('meta.total', 3);
        $this->getJson($this->listUrl('?status=locked'))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->lockedA);
    }

    public function test_form_version_filter_supports_historical_records(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?form_version=PLO_LEGACY'))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->lockedA);
        $this->getJson($this->listUrl('?form_version=PLO_2026'))
            ->assertOk()->assertJsonPath('meta.total', 3);
    }

    public function test_onto_record_id_filter_returns_only_matching_own_link(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?onto_record_id='.$this->ontoA))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->draftA);
    }

    public function test_onto_filter_rejects_mismatched_and_foreign_parents(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?onto_record_id='.$this->ontoB))
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_onto_year_filter_excludes_invalid_and_unlinked_forms(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?year=2026'))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->draftA);
    }

    public function test_handover_date_range_is_inclusive(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?date_from=2026-08-20&date_to=2026-11-02'))
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson($this->listUrl('?date_from=2026-11-02&date_to=2026-11-02'))
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->draftA);
    }

    public function test_date_range_with_no_records_returns_empty_list(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?date_from=2027-01-01&date_to=2027-12-31'))
            ->assertOk()->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');
    }

    public function test_default_sort_is_handover_date_descending(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl())
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->draftA)
            ->assertJsonPath('data.1.id', $this->badLinkA)
            ->assertJsonPath('data.2.id', $this->standaloneA)
            ->assertJsonPath('data.3.id', $this->lockedA);
    }

    public function test_explicit_sort_and_pagination_are_stable(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?sort=handover_date&direction=asc&per_page=1&page=2'))
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $this->standaloneA);
    }

    public function test_forged_owner_filter_does_not_change_tenant(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl('?user_id='.$this->ownerB->id))
            ->assertOk()->assertJsonPath('meta.total', 4);
        $this->getJson($this->showUrl($this->foreignB, '?user_id='.$this->ownerB->id))
            ->assertNotFound();
    }

    public function test_invalid_parameters_return_422(): void
    {
        $this->as($this->ownerA);
        foreach ([
            ['status=sent', 'status'],
            ['year=2019', 'year'],
            ['year=2101', 'year'],
            ['onto_record_id=-1', 'onto_record_id'],
            ['date_from=02-11-2026', 'date_from'],
            ['date_to=not-a-date', 'date_to'],
            ['date_from=2026-12-31&date_to=2026-01-01', 'date_to'],
            ['per_page=0', 'per_page'],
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

    public function test_empty_optional_parameters_use_safe_defaults(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->listUrl(
            '?search=&status=&form_version=&onto_record_id=&year=&date_from=&date_to=&sort=&direction=&per_page='
        ))
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 25);
    }

    public function test_unknown_and_non_numeric_ids_are_not_found(): void
    {
        $this->as($this->ownerA);
        $this->getJson($this->showUrl(999999999))->assertNotFound();
        $this->getJson('/api/v1/waste-tracking-forms/not-a-number')
            ->assertNotFound();
    }

    public function test_write_routes_are_not_registered(): void
    {
        $this->as($this->ownerA);
        $this->postJson($this->listUrl(), [])->assertMethodNotAllowed();
        $this->putJson($this->showUrl($this->draftA), [])->assertMethodNotAllowed();
        $this->patchJson($this->showUrl($this->draftA), [])->assertMethodNotAllowed();
        $this->deleteJson($this->showUrl($this->draftA))->assertMethodNotAllowed();
    }
}
