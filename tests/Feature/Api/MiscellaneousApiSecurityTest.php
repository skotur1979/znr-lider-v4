<?php

namespace Tests\Feature\Api;

use App\Models\Miscellaneous;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Read-only Miscellaneous API security and HTTP contract tests.
 * Uses only a private SQLite :memory: database, never MariaDB.
 */
class MiscellaneousApiSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;

    private Miscellaneous $recordA1;
    private Miscellaneous $recordA2;
    private Miscellaneous $recordB;
    private Miscellaneous $ownerlessRecord;

    private int $categoryA1;
    private int $categoryA2;
    private int $categoryB;
    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // The guard MUST run before creating or dropping any tables.
        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'Miscellaneous API tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Carbon::setTestNow(
            Carbon::parse('2026-11-27 12:00:00', 'Europe/Zagreb')
        );

        $this->createMinimalTestSchema();

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');

        $this->memberA = $this->newUser(
            'org_user',
            $this->ownerA,
            ['miscellaneous' => ['view']]
        );

        $this->superAdmin = $this->newUser('super_admin');

        $this->categoryA1 = $this->newCategory(
            $this->ownerA,
            'Pressure Equipment'
        );

        $this->categoryA2 = $this->newCategory(
            $this->ownerA,
            'Electrical Installations'
        );

        $this->categoryB = $this->newCategory(
            $this->ownerB,
            'Other Tenant Category'
        );

        $this->recordA1 = $this->newRecord(
            $this->ownerA,
            'Alpha Pressure Vessel',
            $this->categoryA1,
            [
                'examiner' => 'Inspector Alpha',
                'report_number' => 'RPT-A1',
                'remark' => 'Unique note Alpha',
                'examination_valid_from' => '2026-01-10',
                'examination_valid_until' => '2026-11-26',
            ]
        );

        $this->recordA2 = $this->newRecord(
            $this->ownerA,
            'Zulu Electrical Test',
            $this->categoryA2,
            [
                'examiner' => 'Inspector Zulu',
                'report_number' => 'RPT-A2',
                'remark' => 'Warehouse remark',
                'examination_valid_from' => '2026-02-15',
                'examination_valid_until' => '2026-12-10',
            ]
        );

        $this->recordB = $this->newRecord(
            $this->ownerB,
            'Other Tenant Confidential Test',
            $this->categoryB,
            [
                'examiner' => 'Foreign Inspector',
                'report_number' => 'RPT-B1',
                'examination_valid_until' => '2027-01-20',
            ]
        );

        $this->ownerlessRecord = $this->newRecord(
            null,
            'Unassigned Historical Examination',
            null,
            [
                'examination_valid_until' => '2027-02-20',
            ]
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createMinimalTestSchema(): void
    {
        Schema::dropIfExists('miscellaneouses');
        Schema::dropIfExists('categories');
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

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create(
            'miscellaneouses',
            function (Blueprint $table): void {
                $table->id();
                $table->string('name', 512);
                $table->string('examiner', 256)->nullable();
                $table->unsignedBigInteger('category_id')->nullable();
                $table->string('report_number', 191)->nullable();
                $table->date('examination_valid_from');
                $table->date('examination_valid_until');
                $table->string('remark', 1024)->nullable();
                $table->json('pdf')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->softDeletes();
                $table->timestamps();
            }
        );
    }

    private function newUser(
        string $role,
        ?User $parent = null,
        ?array $permissions = null
    ): User {
        $number = ++$this->userSequence;

        $id = DB::table('users')->insertGetId([
            'parent_user_id' => $parent?->id,
            'name' => 'Miscellaneous API Test User '.$number,
            'email' => 'misc-api-'.$number.'@example.test',
            'password' => 'unused-in-api-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['miscellaneous']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),
        ]);

        return User::query()->findOrFail($id);
    }

    private function newCategory(
        User $owner,
        string $name
    ): int {
        return (int) DB::table('categories')->insertGetId([
            'user_id' => $owner->id,
            'name' => $name,
        ]);
    }

    private function newRecord(
        ?User $owner,
        string $name,
        ?int $categoryId,
        array $attributes = []
    ): Miscellaneous {
        // Direct insert avoids model activity events.
        $data = array_merge([
            'user_id' => $owner?->id,
            'category_id' => $categoryId,
            'name' => $name,
            'examiner' => 'Default Examiner',
            'report_number' => 'RPT-DEFAULT',
            'examination_valid_from' => '2026-01-01',
            'examination_valid_until' => '2027-01-01',
            'remark' => 'Test remark',
            'pdf' => json_encode([
                'pdfs/private-test-report.pdf',
            ]),
        ], $attributes);

        $id = DB::table('miscellaneouses')->insertGetId($data);

        return Miscellaneous::query()->findOrFail($id);
    }

    private function apiAs(
        User $user,
        array $abilities = ['api:read']
    ): void {
        Sanctum::actingAs($user, $abilities);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/miscellaneous')
            ->assertUnauthorized();

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )->assertUnauthorized();
    }

    public function test_token_without_read_ability_is_rejected(): void
    {
        $this->apiAs($this->ownerA, []);

        $this->getJson('/api/v1/miscellaneous')
            ->assertForbidden();

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )->assertForbidden();
    }

    public function test_subuser_without_view_permission_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'miscellaneous' => [],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/miscellaneous')
            ->assertForbidden();

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )->assertForbidden();
    }

    public function test_create_only_subuser_cannot_read_records(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'miscellaneous' => ['create'],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/miscellaneous')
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

        $this->getJson('/api/v1/miscellaneous')
            ->assertForbidden();
    }

    public function test_inactive_subuser_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/miscellaneous')
            ->assertForbidden();
    }

    public function test_inactive_parent_blocks_subuser(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/miscellaneous')
            ->assertForbidden();
    }

    public function test_organization_admin_sees_only_own_records(): void
    {
        $this->apiAs($this->ownerA);

        $response = $this->getJson('/api/v1/miscellaneous')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $ids = array_column($response->json('data'), 'id');

        $this->assertContains($this->recordA1->id, $ids);
        $this->assertContains($this->recordA2->id, $ids);
        $this->assertNotContains($this->recordB->id, $ids);
        $this->assertNotContains(
            $this->ownerlessRecord->id,
            $ids
        );
    }

    public function test_subuser_sees_its_parent_organization_records(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson('/api/v1/miscellaneous')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $this->recordA1->id
            );
    }

    public function test_foreign_tenant_record_is_not_found_by_direct_url(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordB->id
        )->assertNotFound();
    }

    public function test_ownerless_record_is_not_visible_to_organization(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->ownerlessRecord->id
        )->assertNotFound();

        $this->getJson('/api/v1/miscellaneous')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_own_record_returns_expected_data_and_category(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $this->recordA1->id
            )
            ->assertJsonPath(
                'data.name',
                'Alpha Pressure Vessel'
            )
            ->assertJsonPath(
                'data.category_id',
                $this->categoryA1
            )
            ->assertJsonPath(
                'data.category_name',
                'Pressure Equipment'
            )
            ->assertJsonPath(
                'data.examination_valid_from',
                '2026-01-10'
            )
            ->assertJsonPath(
                'data.examination_valid_until',
                '2026-11-26'
            );
    }

    public function test_soft_deleted_record_is_not_visible(): void
    {
        DB::table('miscellaneouses')
            ->where('id', $this->recordA1->id)
            ->update(['deleted_at' => now()]);

        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )->assertNotFound();

        $this->getJson('/api/v1/miscellaneous')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_superadmin_sees_all_organizations_and_ownerless_records(): void
    {
        $this->apiAs($this->superAdmin);

        $this->getJson('/api/v1/miscellaneous')
            ->assertOk()
            ->assertJsonPath('meta.total', 4);

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordB->id
        )->assertOk();

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->ownerlessRecord->id
        )->assertOk();
    }

    public function test_response_uses_strict_field_whitelist(): void
    {
        $this->apiAs($this->ownerA);

        $index = $this->getJson('/api/v1/miscellaneous')
            ->assertOk()
            ->json('data.0');

        $show = $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )
            ->assertOk()
            ->json('data');

        $expectedKeys = [
            'id',
            'name',
            'category_id',
            'category_name',
            'examiner',
            'report_number',
            'examination_valid_from',
            'examination_valid_until',
            'remark',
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
            ] as $field) {
                $this->assertArrayNotHasKey(
                    $field,
                    $data
                );
            }
        }
    }

    public function test_search_matches_supported_fields_without_crossing_tenants(): void
    {
        $this->apiAs($this->ownerA);

        foreach ([
            'Alpha Pressure Vessel',
            'Inspector Alpha',
            'RPT-A1',
            'Unique note Alpha',
        ] as $search) {
            $this->getJson(
                '/api/v1/miscellaneous?search='
                .rawurlencode($search)
            )
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath(
                    'data.0.id',
                    $this->recordA1->id
                );
        }

        $this->getJson(
            '/api/v1/miscellaneous?search=Confidential'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_category_filter_is_tenant_scoped(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous?category_id='
            .$this->categoryA1
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->recordA1->id
            );

        $this->getJson(
            '/api/v1/miscellaneous?category_id='
            .$this->categoryB
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_foreign_category_link_does_not_expose_foreign_category(): void
    {
        // Simulates a legacy cross-tenant category reference.
        DB::table('miscellaneouses')
            ->where('id', $this->recordA1->id)
            ->update([
                'category_id' => $this->categoryB,
            ]);

        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )
            ->assertOk()
            ->assertJsonPath('data.category_id', null)
            ->assertJsonPath('data.category_name', null);

        $this->getJson(
            '/api/v1/miscellaneous?category_id='
            .$this->categoryB
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_due_date_filters_are_inclusive(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous'
            .'?due_from=2026-11-26&due_to=2026-11-26'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->recordA1->id
            );

        $this->getJson(
            '/api/v1/miscellaneous'
            .'?due_from=2026-12-01&due_to=2026-12-31'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->recordA2->id
            );
    }

    public function test_expiry_status_filters_use_zagreb_today_and_30_days(): void
    {
        $this->apiAs($this->ownerA);

        // Frozen today: 2026-11-27.
        $this->getJson(
            '/api/v1/miscellaneous?expiry_status=expired'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->recordA1->id
            );

        $this->getJson(
            '/api/v1/miscellaneous?expiry_status=soon'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->recordA2->id
            );

        $this->getJson(
            '/api/v1/miscellaneous?expiry_status=valid'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        DB::table('miscellaneouses')
            ->where('id', $this->recordA2->id)
            ->update([
                'examination_valid_until' => '2027-02-01',
            ]);

        $this->getJson(
            '/api/v1/miscellaneous?expiry_status=valid'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->recordA2->id
            );
    }

    public function test_sorting_and_pagination_are_consistent(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous'
            .'?sort=name&direction=desc&per_page=1&page=2'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->recordA1->id
            );
    }

    public function test_default_sort_uses_examination_expiry_ascending(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/miscellaneous')
            ->assertOk()
            ->assertJsonPath(
                'data.0.id',
                $this->recordA1->id
            )
            ->assertJsonPath(
                'data.1.id',
                $this->recordA2->id
            );
    }

    public function test_invalid_parameters_return_validation_errors(): void
    {
        $this->apiAs($this->ownerA);

        foreach ([
            ['per_page=101', 'per_page'],
            ['page=-1', 'page'],
            ['sort=user_id', 'sort'],
            ['direction=sideways', 'direction'],
            ['category_id=-1', 'category_id'],
            ['category_id=abc', 'category_id'],
            ['expiry_status=unknown', 'expiry_status'],
            ['due_from=invalid', 'due_from'],
            ['due_to=2026-99-99', 'due_to'],
            [
                'due_from=2026-12-20&due_to=2026-12-19',
                'due_to',
            ],
            [
                'search='.str_repeat('x', 201),
                'search',
            ],
        ] as [$query, $field]) {
            $this->getJson(
                '/api/v1/miscellaneous?'.$query
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_empty_optional_parameters_use_defaults(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous'
            .'?search=&category_id=&expiry_status='
            .'&sort=&direction=&per_page='
        )
            ->assertOk()
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_write_methods_are_not_registered(): void
    {
        $this->apiAs($this->ownerA);

        $this->postJson(
            '/api/v1/miscellaneous',
            []
        )->assertMethodNotAllowed();

        $this->patchJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id,
            []
        )->assertMethodNotAllowed();

        $this->deleteJson(
            '/api/v1/miscellaneous/'.$this->recordA1->id
        )->assertMethodNotAllowed();
    }

    public function test_unknown_or_non_numeric_record_id_is_not_found(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/miscellaneous/999999999'
        )->assertNotFound();

        $this->getJson(
            '/api/v1/miscellaneous/not-a-number'
        )->assertNotFound();
    }
}
