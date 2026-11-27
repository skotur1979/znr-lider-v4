<?php

namespace Tests\Feature\Api;

use App\Models\Fire;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Read-only Fires API security and HTTP contract tests.
 *
 * Uses a private SQLite :memory: database only.
 * Never modifies the development MariaDB database.
 */
class FiresApiSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;

    private Fire $fireA1;
    private Fire $fireA2;
    private Fire $fireB;
    private Fire $fireWithoutOwner;

    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // This MUST run before any schema modification.
        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'Fires API tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        $this->createMinimalTestSchema();

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');

        $this->memberA = $this->newUser(
            'org_user',
            $this->ownerA,
            ['fires' => ['view']]
        );

        $this->superAdmin = $this->newUser('super_admin');

        $this->fireA1 = $this->newFire(
            $this->ownerA,
            'Production Hall A',
            [
                'type' => 'CO2 5kg',
                'factory_number_year_of_production' => 'FAC-A1',
                'serial_label_number' => 'LBL-A1',
                'examination_valid_from' => '2026-01-20',
                'examination_valid_until' => '2027-01-20',
                'regular_examination_valid_from' => '2026-01-31',
                'service' => 'Service Alpha',
            ]
        );

        $this->fireA2 = $this->newFire(
            $this->ownerA,
            'Warehouse A',
            [
                'type' => 'Powder 6kg',
                'factory_number_year_of_production' => 'FAC-A2',
                'serial_label_number' => 'LBL-A2',
                'examination_valid_from' => '2026-02-20',
                'examination_valid_until' => '2027-02-20',
                'regular_examination_valid_from' => '2026-04-15',
                'service' => 'Service Beta',
            ]
        );

        $this->fireB = $this->newFire(
            $this->ownerB,
            'Other Tenant Building',
            [
                'type' => 'Water 9L',
                'factory_number_year_of_production' => 'FAC-B1',
                'serial_label_number' => 'LBL-B1',
                'examination_valid_until' => '2027-03-20',
                'service' => 'Other Service',
            ]
        );

        // Real fires.user_id column is nullable.
        $this->fireWithoutOwner = $this->newFire(
            null,
            'Unassigned Fire Extinguisher',
            [
                'examination_valid_until' => '2027-04-20',
            ]
        );
    }

    private function createMinimalTestSchema(): void
    {
        Schema::dropIfExists('fires');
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

        Schema::create('fires', function (Blueprint $table): void {
            $table->id();
            $table->string('place');
            $table->string('type')->nullable();
            $table->string(
                'factory_number_year_of_production',
                125
            )->nullable();
            $table->string(
                'serial_label_number',
                125
            )->nullable();

            $table->date('examination_valid_from');
            $table->date('examination_valid_until');
            $table->date('regular_examination_valid_from');

            $table->string('service', 125)->nullable();
            $table->string('visible')->nullable();
            $table->string('remark', 1024)->nullable();
            $table->string('action', 1024)->nullable();
            $table->json('pdf')->nullable();

            $table->unsignedBigInteger('user_id')->nullable();

            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function newUser(
        string $role,
        ?User $parent = null,
        ?array $permissions = null
    ): User {
        $number = ++$this->userSequence;

        $id = DB::table('users')->insertGetId([
            'parent_user_id' => $parent?->id,
            'name' => 'Fires API Test User '.$number,
            'email' => 'fires-api-'.$number.'@example.test',
            'password' => 'unused-in-api-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['fires']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),
        ]);

        return User::query()->findOrFail($id);
    }

    private function newFire(
        ?User $owner,
        string $place,
        array $attributes = []
    ): Fire {
        // Direct insert avoids model activity events.
        $data = array_merge([
            'user_id' => $owner?->id,
            'place' => $place,
            'type' => 'Powder 6kg',
            'factory_number_year_of_production' => 'DEFAULT-FAC',
            'serial_label_number' => 'DEFAULT-LBL',
            'examination_valid_from' => '2026-01-01',
            'examination_valid_until' => '2027-01-01',
            'regular_examination_valid_from' => '2026-01-01',
            'service' => 'Default Service',
            'visible' => 'Yes',
            'remark' => 'Internal test remark',
            'action' => 'Internal test action',
            'pdf' => json_encode([
                'private/fire-service-report.pdf',
            ]),
        ], $attributes);

        $id = DB::table('fires')->insertGetId($data);

        return Fire::query()->findOrFail($id);
    }

    private function apiAs(
        User $user,
        array $abilities = ['api:read']
    ): void {
        Sanctum::actingAs($user, $abilities);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/fires')
            ->assertUnauthorized();

        $this->getJson(
            '/api/v1/fires/'.$this->fireA1->id
        )->assertUnauthorized();
    }

    public function test_token_without_read_ability_is_rejected(): void
    {
        $this->apiAs($this->ownerA, []);

        $this->getJson('/api/v1/fires')
            ->assertForbidden();

        $this->getJson(
            '/api/v1/fires/'.$this->fireA1->id
        )->assertForbidden();
    }

    public function test_subuser_without_view_permission_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'fires' => [],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/fires')
            ->assertForbidden();

        $this->getJson(
            '/api/v1/fires/'.$this->fireA1->id
        )->assertForbidden();
    }

    public function test_create_only_subuser_cannot_read_fires(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'fires' => ['create'],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/fires')
            ->assertForbidden();
    }

    public function test_disabled_module_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update([
                'quick_actions' => json_encode([]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/fires')
            ->assertForbidden();
    }

    public function test_inactive_subuser_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/fires')
            ->assertForbidden();
    }

    public function test_inactive_parent_blocks_subuser(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/fires')
            ->assertForbidden();
    }

    public function test_organization_admin_sees_only_own_fires(): void
    {
        $this->apiAs($this->ownerA);

        $response = $this->getJson('/api/v1/fires');

        $response->assertOk()
            ->assertJsonPath('meta.total', 2);

        $ids = array_column(
            $response->json('data'),
            'id'
        );

        $this->assertContains($this->fireA1->id, $ids);
        $this->assertContains($this->fireA2->id, $ids);
        $this->assertNotContains($this->fireB->id, $ids);
        $this->assertNotContains(
            $this->fireWithoutOwner->id,
            $ids
        );
    }

    public function test_subuser_sees_parent_organization_fires(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson('/api/v1/fires')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getJson(
            '/api/v1/fires/'.$this->fireA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $this->fireA1->id
            );
    }

    public function test_foreign_tenant_record_is_not_found(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson(
            '/api/v1/fires/'.$this->fireB->id
        )->assertNotFound();
    }

    public function test_ownerless_fire_is_not_visible_to_organization(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/fires/'.$this->fireWithoutOwner->id
        )->assertNotFound();

        $this->getJson('/api/v1/fires')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_own_record_returns_expected_data_and_dates(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/fires/'.$this->fireA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $this->fireA1->id
            )
            ->assertJsonPath(
                'data.place',
                'Production Hall A'
            )
            ->assertJsonPath(
                'data.examination_valid_from',
                '2026-01-20'
            )
            ->assertJsonPath(
                'data.examination_valid_until',
                '2027-01-20'
            )
            ->assertJsonPath(
                'data.regular_examination_valid_from',
                '2026-01-31'
            );
    }

    public function test_regular_inspection_due_date_uses_three_months_without_overflow(): void
    {
        $this->apiAs($this->ownerA);

        // 31 January + 3 months => 30 April.
        $this->getJson(
            '/api/v1/fires/'.$this->fireA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.regular_examination_valid_until',
                '2026-04-30'
            )
            ->assertJsonPath(
                'data.regular_examination_valid_from',
                '2026-01-31'
            );
    }

    public function test_soft_deleted_fire_is_not_visible(): void
    {
        DB::table('fires')
            ->where('id', $this->fireA1->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/fires/'.$this->fireA1->id
        )->assertNotFound();

        $this->getJson('/api/v1/fires')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_superadmin_sees_all_fires_including_ownerless(): void
    {
        $this->apiAs($this->superAdmin);

        $this->getJson('/api/v1/fires')
            ->assertOk()
            ->assertJsonPath('meta.total', 4);

        $this->getJson(
            '/api/v1/fires/'.$this->fireB->id
        )->assertOk();

        $this->getJson(
            '/api/v1/fires/'.$this->fireWithoutOwner->id
        )->assertOk();
    }

    public function test_response_uses_strict_field_whitelist(): void
    {
        $this->apiAs($this->ownerA);

        $index = $this->getJson('/api/v1/fires')
            ->assertOk()
            ->json('data.0');

        $show = $this->getJson(
            '/api/v1/fires/'.$this->fireA1->id
        )
            ->assertOk()
            ->json('data');

        $expectedKeys = [
            'id',
            'place',
            'type',
            'factory_number_year_of_production',
            'serial_label_number',
            'examination_valid_from',
            'examination_valid_until',
            'regular_examination_valid_from',
            'regular_examination_valid_until',
            'service',
            'visible',
            'remark',
            'action',
        ];

        foreach ([$index, $show] as $data) {
            $this->assertSame(
                $expectedKeys,
                array_keys($data)
            );

            foreach ([
                'user_id',
                'pdf',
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
            'Production Hall A',
            'CO2 5kg',
            'FAC-A1',
            'LBL-A1',
            'Service Alpha',
        ] as $search) {
            $this->getJson(
                '/api/v1/fires?search='
                .rawurlencode($search)
            )
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath(
                    'data.0.id',
                    $this->fireA1->id
                );
        }

        $this->getJson(
            '/api/v1/fires?search=Other%20Tenant'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_type_filter_is_tenant_scoped(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/fires?type=CO2%205kg'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->fireA1->id
            );

        $this->getJson(
            '/api/v1/fires?type=Water%209L'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_service_due_date_filters_are_inclusive(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/fires'
            .'?service_due_from=2027-01-20'
            .'&service_due_to=2027-01-20'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->fireA1->id
            );

        $this->getJson(
            '/api/v1/fires'
            .'?service_due_from=2027-02-01'
            .'&service_due_to=2027-02-28'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->fireA2->id
            );
    }

    public function test_sorting_and_pagination_are_consistent(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/fires'
            .'?sort=place&direction=desc&per_page=1&page=2'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->fireA1->id
            );
    }

    public function test_default_sort_uses_periodic_service_due_date(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/fires')
            ->assertOk()
            ->assertJsonPath(
                'data.0.id',
                $this->fireA1->id
            )
            ->assertJsonPath(
                'data.1.id',
                $this->fireA2->id
            );
    }

    public function test_invalid_parameters_return_validation_errors(): void
    {
        $this->apiAs($this->ownerA);

        foreach ([
            ['per_page=101', 'per_page'],
            ['page=-1', 'page'],
            ['sort=user_id', 'sort'],
            ['sort=regular_examination_valid_until', 'sort'],
            ['direction=sideways', 'direction'],
            ['service_due_from=invalid', 'service_due_from'],
            ['service_due_to=2026-99-99', 'service_due_to'],
            ['search='.str_repeat('x', 201), 'search'],
            ['type='.str_repeat('x', 256), 'type'],
        ] as [$query, $field]) {
            $this->getJson(
                '/api/v1/fires?'.$query
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_empty_optional_parameters_use_defaults(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/fires'
            .'?search=&type=&sort=&direction=&per_page='
        )
            ->assertOk()
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_write_methods_are_not_registered(): void
    {
        $this->apiAs($this->ownerA);

        $this->postJson(
            '/api/v1/fires',
            []
        )->assertMethodNotAllowed();

        $this->patchJson(
            '/api/v1/fires/'.$this->fireA1->id,
            []
        )->assertMethodNotAllowed();

        $this->deleteJson(
            '/api/v1/fires/'.$this->fireA1->id
        )->assertMethodNotAllowed();
    }
}
