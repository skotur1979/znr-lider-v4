<?php

namespace Tests\Feature\Api;

use App\Models\Machine;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Read-only Machines API security and HTTP contract tests.
 *
 * Uses minimal tables in an isolated SQLite :memory: database.
 * Never modifies the application's MySQL database.
 */
class MachinesApiSecurityTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private User $memberA;

    private User $superAdmin;

    private Machine $machineA1;

    private Machine $machineA2;

    private Machine $machineB;

    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Guard MUST run before creating or dropping test tables.
        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'Machines API security tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        $this->createMinimalTestSchema();

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');

        $this->memberA = $this->newUser(
            'org_user',
            $this->ownerA,
            ['machines' => ['view']]
        );

        $this->superAdmin = $this->newUser('super_admin');

        $this->machineA1 = $this->newMachine(
            $this->ownerA,
            'Alpha Press',
            [
                'manufacturer' => 'Acme',
                'factory_number' => 'FAC-A1',
                'inventory_number' => 'INV-A1',
                'location' => 'Production Hall A',
                'examination_valid_until' => '2027-01-10',
            ]
        );

        $this->machineA2 = $this->newMachine(
            $this->ownerA,
            'Zulu Conveyor',
            [
                'manufacturer' => 'Globex',
                'factory_number' => 'FAC-A2',
                'inventory_number' => 'INV-A2',
                'location' => 'Warehouse A',
                'examination_valid_until' => '2027-02-10',
            ]
        );

        $this->machineB = $this->newMachine(
            $this->ownerB,
            'Other Tenant Press',
            [
                'manufacturer' => 'Other Manufacturer',
                'factory_number' => 'FAC-B1',
                'inventory_number' => 'INV-B1',
                'location' => 'Production Hall B',
                'examination_valid_until' => '2027-03-10',
            ]
        );
    }

    private function createMinimalTestSchema(): void
    {
        Schema::dropIfExists('machines');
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

        Schema::create('machines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('name');
            $table->string('manufacturer')->nullable();
            $table->string('factory_number')->nullable();
            $table->string('inventory_number')->nullable();
            $table->string('location')->nullable();
            $table->date('examination_valid_from')->nullable();
            $table->date('examination_valid_until')->nullable();
            $table->string('examined_by')->nullable();
            $table->string('report_number')->nullable();
            $table->text('pdf')->nullable();
            $table->text('remark')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function newUser(
        string $role,
        ?User $parent = null,
        ?array $permissions = null,
        bool $active = true
    ): User {
        $number = ++$this->userSequence;

        $id = DB::table('users')->insertGetId([
            'parent_user_id' => $parent?->id,
            'name' => 'Machines API Test User '.$number,
            'email' => 'machines-api-test-'.$number.'@example.test',
            'password' => 'unused-in-api-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => $active,
            'quick_actions' => json_encode(['machines']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),
        ]);

        return User::query()->findOrFail($id);
    }

    private function newMachine(
        User $owner,
        string $name,
        array $attributes = []
    ): Machine {
        $data = array_merge([
            'user_id' => $owner->id,
            'name' => $name,
            'manufacturer' => 'Default Manufacturer',
            'factory_number' => 'DEFAULT-FACTORY',
            'inventory_number' => 'DEFAULT-INVENTORY',
            'location' => 'Default Location',
            'examination_valid_from' => '2026-01-10',
            'examination_valid_until' => '2027-01-10',
            'examined_by' => 'Test Inspector',
            'report_number' => 'RPT-PRIVATE-1',
            'pdf' => json_encode(['pdfs/private-document.pdf']),
            'remark' => 'Internal note not included in API',
        ], $attributes);

        $id = DB::table('machines')->insertGetId($data);

        return Machine::query()->findOrFail($id);
    }

    private function apiAs(
        User $user,
        array $abilities = ['api:read']
    ): void {
        Sanctum::actingAs($user, $abilities);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/machines')
            ->assertUnauthorized();

        $this->getJson(
            '/api/v1/machines/'.$this->machineA1->id
        )->assertUnauthorized();
    }

    public function test_token_without_read_ability_is_rejected(): void
    {
        $this->apiAs($this->ownerA, []);

        $this->getJson('/api/v1/machines')
            ->assertForbidden();

        $this->getJson(
            '/api/v1/machines/'.$this->machineA1->id
        )->assertForbidden();
    }

    public function test_user_without_machines_view_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'machines' => [],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/machines')
            ->assertForbidden();

        $this->getJson(
            '/api/v1/machines/'.$this->machineA1->id
        )->assertForbidden();
    }

    public function test_create_only_subuser_cannot_read_machines(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'machines' => ['create'],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/machines')
            ->assertForbidden();
    }

    public function test_disabled_module_is_rejected_even_with_view_permission(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update([
                'quick_actions' => json_encode([]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/machines')
            ->assertForbidden();
    }

    public function test_inactive_user_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'is_active' => false,
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/machines')
            ->assertForbidden();
    }

    public function test_inactive_parent_blocks_subuser(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update([
                'is_active' => false,
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/machines')
            ->assertForbidden();
    }

    public function test_organization_admin_sees_only_own_machines(): void
    {
        $this->apiAs($this->ownerA);

        $response = $this->getJson('/api/v1/machines');

        $response->assertOk()
            ->assertJsonPath('meta.total', 2);

        $ids = array_column(
            $response->json('data'),
            'id'
        );

        $this->assertContains($this->machineA1->id, $ids);
        $this->assertContains($this->machineA2->id, $ids);
        $this->assertNotContains($this->machineB->id, $ids);
    }

    public function test_subuser_sees_its_parent_organization_machines(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson('/api/v1/machines')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getJson(
            '/api/v1/machines/'.$this->machineA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $this->machineA1->id
            );
    }

    public function test_other_tenant_record_is_404_for_direct_url(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson(
            '/api/v1/machines/'.$this->machineB->id
        )->assertNotFound();
    }

    public function test_own_record_is_accessible_with_expected_dates(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/machines/'.$this->machineA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $this->machineA1->id
            )
            ->assertJsonPath(
                'data.name',
                'Alpha Press'
            )
            ->assertJsonPath(
                'data.examination_valid_from',
                '2026-01-10'
            )
            ->assertJsonPath(
                'data.examination_valid_until',
                '2027-01-10'
            );
    }

    public function test_soft_deleted_machine_is_not_visible(): void
    {
        DB::table('machines')
            ->where('id', $this->machineA1->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/machines/'.$this->machineA1->id
        )->assertNotFound();

        $this->getJson('/api/v1/machines')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_superadmin_sees_machines_across_organizations(): void
    {
        $this->apiAs($this->superAdmin);

        $this->getJson('/api/v1/machines')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->getJson(
            '/api/v1/machines/'.$this->machineB->id
        )->assertOk();
    }

    public function test_api_response_contains_only_public_whitelisted_fields(): void
    {
        $this->apiAs($this->ownerA);

        $index = $this->getJson('/api/v1/machines')
            ->assertOk()
            ->json('data.0');

        $show = $this->getJson(
            '/api/v1/machines/'.$this->machineA1->id
        )
            ->assertOk()
            ->json('data');

        $expectedKeys = [
            'id',
            'name',
            'manufacturer',
            'factory_number',
            'inventory_number',
            'location',
            'examination_valid_from',
            'examination_valid_until',
            'examined_by',
            'report_number',
        ];

        foreach ([$index, $show] as $data) {
            $this->assertSame(
                $expectedKeys,
                array_keys($data)
            );

            foreach ([
                'user_id',
                'pdf',
                'remark',
                'deleted_at',
                'qr_code',
                'qr_token',
            ] as $privateField) {
                $this->assertArrayNotHasKey(
                    $privateField,
                    $data
                );
            }
        }
    }

    public function test_search_matches_supported_fields_within_tenant(): void
    {
        $this->apiAs($this->ownerA);

        foreach ([
            'Alpha',
            'Acme',
            'FAC-A1',
            'INV-A1',
            'Production Hall A',
        ] as $search) {
            $this->getJson(
                '/api/v1/machines?search='
                .rawurlencode($search)
            )
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath(
                    'data.0.id',
                    $this->machineA1->id
                );
        }

        $this->getJson('/api/v1/machines?search=Other')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_pagination_and_sorting_are_consistent(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/machines'
            .'?sort=name&direction=desc&per_page=1&page=2'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->machineA1->id
            );
    }

    public function test_default_sort_uses_examination_expiry_date(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/machines')
            ->assertOk()
            ->assertJsonPath(
                'data.0.id',
                $this->machineA1->id
            )
            ->assertJsonPath(
                'data.1.id',
                $this->machineA2->id
            );
    }

    public function test_invalid_query_parameters_are_rejected(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/machines?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');

        $this->getJson('/api/v1/machines?sort=user_id')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sort');

        $this->getJson('/api/v1/machines?direction=sideways')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('direction');

        $this->getJson('/api/v1/machines?page=-1')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page');

        $this->getJson(
            '/api/v1/machines?search='
            .str_repeat('x', 201)
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');
    }

    public function test_empty_optional_parameters_use_safe_defaults(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/machines?search=&sort=&direction=&per_page='
        )
            ->assertOk()
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.total', 2);
    }
}
