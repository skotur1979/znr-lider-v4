<?php

namespace Tests\Feature\Api;

use App\Models\Kpi;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Read-only KPI API contract/security tests.
 * Uses SQLite :memory: exclusively; never touches local MariaDB.
 */
class KpisApiSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;

    private Kpi $globalLta;
    private Kpi $globalNearMiss;
    private Kpi $orgNearMiss;
    private Kpi $orgQuality;
    private Kpi $foreignKpi;
    private Kpi $globalHours;
    private Kpi $orgHours;
    private Kpi $trashedKpi;

    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Safety guard BEFORE any schema modification.
        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'KPI API tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Carbon::setTestNow(
            Carbon::parse(
                '2026-11-28 12:00:00',
                'Europe/Zagreb'
            )
        );

        $this->createMinimalSchema();

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');

        $this->memberA = $this->newUser(
            'org_user',
            $this->ownerA
        );

        $this->superAdmin = $this->newUser(
            'super_admin'
        );

        $this->globalLta = $this->newKpi(
            null,
            'LTA Count',
            [
                'slug' => 'lta-count',
                'source_key' => 'lta_count',
                'direction' => 'lower_better',
                'calculation_type' => 'automatic',
                'target_value' => 0,
                'warning_offset' => 1,
                'sort_order' => 20,
                'description' => 'Lost time accident count',
            ]
        );

        $this->globalNearMiss = $this->newKpi(
            null,
            'Near Miss',
            [
                'slug' => 'near-miss-global',
                'source_key' => 'near_miss_count',
                'direction' => 'higher_better',
                'calculation_type' => 'automatic',
                'target_value' => 3,
                'warning_offset' => 1,
                'sort_order' => 10,
            ]
        );

        /*
         * Organizational copy replaces the global
         * Near Miss KPI for organization A.
         */
        $this->orgNearMiss = $this->newKpi(
            $this->ownerA,
            'Near Miss A',
            [
                'slug' => 'near-miss-org-a',
                'source_key' => 'near_miss_count',
                'direction' => 'higher_better',
                'calculation_type' => 'automatic',
                'target_value' => 5,
                'warning_offset' => 1,
                'sort_order' => 30,
            ]
        );

        $this->orgQuality = $this->newKpi(
            $this->ownerA,
            'Quality Score A',
            [
                'slug' => 'quality-score-org-a',
                'category' => 'Kvaliteta',
                'calculation_type' => 'manual',
                'target_value' => 95,
                'warning_offset' => 2,
                'is_active' => false,
                'show_on_dashboard' => false,
                'sort_order' => 40,
            ]
        );

        $this->foreignKpi = $this->newKpi(
            $this->ownerB,
            'Other Tenant Secret',
            [
                'slug' => 'secret-org-b',
                'target_value' => 10,
                'sort_order' => 50,
            ]
        );

        $this->globalHours = $this->newKpi(
            null,
            'Working Hours',
            [
                'slug' => 'working-hours-global',
                'direction' => 'target_value',
                'target_value' => 1000,
                'warning_offset' => 5,
                'sort_order' => 60,
            ]
        );

        /*
         * Same name, both source_key NULL:
         * organization copy hides the global one.
         */
        $this->orgHours = $this->newKpi(
            $this->ownerA,
            'Working Hours',
            [
                'slug' => 'working-hours-org-a',
                'direction' => 'target_value',
                'target_value' => 1000,
                'warning_offset' => 5,
                'sort_order' => 70,
            ]
        );

        $this->trashedKpi = $this->newKpi(
            $this->ownerA,
            'Trashed KPI',
            [
                'slug' => 'trashed-org-a',
                'sort_order' => 80,
                'deleted_at' => '2026-11-01 10:00:00',
            ]
        );

        /*
         * Same global KPI, different organization values.
         */
        $this->newValue(
            $this->globalLta,
            $this->ownerA,
            11,
            2026,
            2
        );

        $this->newValue(
            $this->globalLta,
            $this->ownerB,
            11,
            2026,
            99
        );

        $this->newValue(
            $this->globalLta,
            $this->ownerA,
            1,
            2026,
            3
        );

        $this->newValue(
            $this->orgNearMiss,
            $this->ownerA,
            11,
            2026,
            4
        );

        /*
         * Deliberately inconsistent foreign value
         * attached to an organization A KPI.
         */
        $this->newValue(
            $this->orgNearMiss,
            $this->ownerB,
            11,
            2026,
            888
        );

        $this->newValue(
            $this->globalNearMiss,
            $this->ownerB,
            11,
            2026,
            3
        );

        $this->newValue(
            $this->globalNearMiss,
            $this->ownerA,
            11,
            2026,
            77
        );

        $this->newValue(
            $this->orgHours,
            $this->ownerA,
            11,
            2026,
            1110
        );

        $this->newValue(
            $this->foreignKpi,
            $this->ownerB,
            11,
            2026,
            1
        );

        /*
         * KPI target history.
         */
        $this->newOverride(
            $this->globalLta,
            $this->ownerA,
            12,
            2025,
            8,
            2
        );

        $this->newOverride(
            $this->globalLta,
            $this->ownerA,
            10,
            2026,
            2,
            0.5
        );

        $this->newOverride(
            $this->globalLta,
            $this->ownerB,
            10,
            2026,
            999,
            0
        );

        $this->newOverride(
            $this->orgNearMiss,
            $this->ownerA,
            10,
            2026,
            5,
            1
        );

        $this->newOverride(
            $this->orgHours,
            $this->ownerA,
            11,
            2026,
            1100,
            5
        );

        /*
         * Undated legacy override must not replace
         * a period-specific target.
         */
        $this->newOverride(
            $this->globalLta,
            $this->ownerA,
            null,
            null,
            12345,
            99
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('kpi_target_overrides');
        Schema::dropIfExists('kpi_values');
        Schema::dropIfExists('kpis');
        Schema::dropIfExists('users');

        Schema::create(
            'users',
            function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger(
                    'parent_user_id'
                )->nullable();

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
            }
        );

        Schema::create(
            'kpis',
            function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('slug')->unique();
                $table->string('category')->default('ZNR');
                $table->string('unit')->nullable();

                $table->decimal(
                    'target_value',
                    18,
                    4
                )->nullable();

                $table->decimal(
                    'warning_offset',
                    18,
                    4
                )->nullable();

                $table->string('direction')
                    ->default('lower_better');

                $table->string('calculation_type')
                    ->default('manual');

                $table->string('source_key')->nullable();
                $table->text('description')->nullable();

                $table->boolean('is_active')->default(true);
                $table->boolean('show_on_dashboard')
                    ->default(true);

                $table->unsignedInteger('sort_order')
                    ->default(0);

                $table->unsignedBigInteger('user_id')
                    ->nullable();

                $table->softDeletes();
                $table->timestamps();
            }
        );

        Schema::create(
            'kpi_values',
            function (Blueprint $table): void {
                $table->id();

                $table->unsignedBigInteger('kpi_id');
                $table->unsignedBigInteger('user_id');

                $table->unsignedTinyInteger('month');
                $table->unsignedSmallInteger('year');

                $table->decimal(
                    'value',
                    18,
                    4
                )->nullable();

                $table->boolean('auto_generated')
                    ->default(false);

                $table->string('source_label')->nullable();
                $table->text('note')->nullable();
                $table->timestamps();

                $table->unique([
                    'kpi_id',
                    'user_id',
                    'month',
                    'year',
                ]);
            }
        );

        Schema::create(
            'kpi_target_overrides',
            function (Blueprint $table): void {
                $table->id();

                $table->unsignedBigInteger('kpi_id');
                $table->unsignedBigInteger('user_id');

                $table->unsignedTinyInteger('month')
                    ->nullable();

                $table->unsignedSmallInteger('year')
                    ->nullable();

                $table->decimal(
                    'target_value',
                    15,
                    4
                )->nullable();

                $table->decimal(
                    'warning_offset',
                    15,
                    4
                )->nullable();

                $table->timestamps();

                $table->unique([
                    'kpi_id',
                    'user_id',
                    'year',
                    'month',
                ]);
            }
        );
    }

    private function newUser(
        string $role,
        ?User $parent = null
    ): User {
        $number = ++$this->userSequence;

        $id = DB::table('users')->insertGetId([
            'parent_user_id' => $parent?->id,
            'name' => 'KPI API Test User '.$number,
            'email' => 'kpi-api-'.$number.'@example.test',
            'password' => 'unused-in-api-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['kpis']),
            'module_permissions' => null,
        ]);

        return User::query()->findOrFail($id);
    }

    private function newKpi(
        ?User $owner,
        string $name,
        array $attributes = []
    ): Kpi {
        $data = array_merge([
            'name' => $name,

            'slug' =>
                'test-kpi-'
                .str_replace(' ', '-', strtolower($name))
                .'-'.($owner?->id ?? 'global'),

            'category' => 'ZNR',
            'unit' => 'broj',
            'target_value' => 0,
            'warning_offset' => 1,
            'direction' => 'lower_better',
            'calculation_type' => 'manual',
            'source_key' => null,
            'description' => null,
            'is_active' => true,
            'show_on_dashboard' => true,
            'sort_order' => 0,
            'user_id' => $owner?->id,
            'deleted_at' => null,
        ], $attributes);

        /*
         * Raw insert avoids activity and slug events.
         */
        $id = DB::table('kpis')->insertGetId($data);

        return Kpi::withTrashed()->findOrFail($id);
    }

    private function newValue(
        Kpi $kpi,
        User $owner,
        int $month,
        int $year,
        float $value
    ): void {
        DB::table('kpi_values')->insert([
            'kpi_id' => $kpi->id,
            'user_id' => $owner->id,
            'month' => $month,
            'year' => $year,
            'value' => $value,
            'auto_generated' => true,
            'source_label' => 'INTERNAL SOURCE LABEL',
            'note' => 'PRIVATE KPI VALUE NOTE',
        ]);
    }

    private function newOverride(
        Kpi $kpi,
        User $owner,
        ?int $month,
        ?int $year,
        float $target,
        float $warningOffset
    ): void {
        DB::table('kpi_target_overrides')->insert([
            'kpi_id' => $kpi->id,
            'user_id' => $owner->id,
            'month' => $month,
            'year' => $year,
            'target_value' => $target,
            'warning_offset' => $warningOffset,
        ]);
    }

    private function apiAs(
        User $user,
        array $abilities = ['api:read']
    ): void {
        Sanctum::actingAs($user, $abilities);
    }

    private function endpoint(
        ?Kpi $kpi = null,
        string $query = ''
    ): string {
        return '/api/v1/kpis'
            .($kpi ? '/'.$kpi->id : '')
            .$query;
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson(
            $this->endpoint()
        )->assertUnauthorized();

        $this->getJson(
            $this->endpoint($this->globalLta)
        )->assertUnauthorized();
    }

    public function test_token_without_api_read_ability_is_rejected(): void
    {
        $this->apiAs($this->ownerA, []);

        $this->getJson(
            $this->endpoint()
        )->assertForbidden();

        $this->getJson(
            $this->endpoint($this->globalLta)
        )->assertForbidden();
    }

    public function test_disabled_kpi_module_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update([
                'quick_actions' => json_encode([]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson(
            $this->endpoint()
        )->assertForbidden();
    }

    public function test_inactive_subuser_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson(
            $this->endpoint()
        )->assertForbidden();
    }

    public function test_inactive_parent_blocks_subuser(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson(
            $this->endpoint()
        )->assertForbidden();
    }

    public function test_subuser_follows_existing_non_granular_kpi_policy(): void
    {
        /*
         * KPI is not part of User::CONTROLLED_MODULES.
         * Existing application behavior is preserved.
         */
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'kpis' => [],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 4);
    }

    public function test_owner_sees_only_visible_global_and_own_definitions(): void
    {
        $this->apiAs($this->ownerA);

        $response = $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 4);

        $ids = array_column(
            $response->json('data'),
            'id'
        );

        foreach ([
            $this->globalLta,
            $this->orgNearMiss,
            $this->orgQuality,
            $this->orgHours,
        ] as $kpi) {
            $this->assertContains($kpi->id, $ids);
        }

        foreach ([
            $this->globalNearMiss,
            $this->globalHours,
            $this->foreignKpi,
            $this->trashedKpi,
        ] as $kpi) {
            $this->assertNotContains($kpi->id, $ids);
        }
    }

    public function test_second_owner_sees_different_global_definitions_and_own_definition(): void
    {
        $this->apiAs($this->ownerB);

        $response = $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 4);

        $ids = array_column(
            $response->json('data'),
            'id'
        );

        foreach ([
            $this->globalLta,
            $this->globalNearMiss,
            $this->globalHours,
            $this->foreignKpi,
        ] as $kpi) {
            $this->assertContains($kpi->id, $ids);
        }

        $this->assertNotContains(
            $this->orgNearMiss->id,
            $ids
        );
    }

    public function test_subuser_sees_organization_kpis_and_owner_values(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson($this->endpoint())
            ->assertOk()
            ->assertJsonPath('meta.total', 4);

        $this->getJson(
            $this->endpoint($this->globalLta)
        )
            ->assertOk()
            ->assertJsonPath('data.value', 2)
            ->assertJsonPath('data.target_value', 2);
    }

    public function test_direct_foreign_kpi_url_is_not_found(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson(
            $this->endpoint($this->foreignKpi)
        )->assertNotFound();
    }

    public function test_global_kpi_shadowed_by_source_key_is_not_accessible_directly(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint($this->globalNearMiss)
        )->assertNotFound();

        $this->getJson(
            $this->endpoint($this->orgNearMiss)
        )
            ->assertOk()
            ->assertJsonPath(
                'data.scope',
                'organization'
            );
    }

    public function test_global_kpi_shadowed_by_name_is_not_accessible_directly(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint($this->globalHours)
        )->assertNotFound();

        $this->getJson(
            $this->endpoint($this->orgHours)
        )->assertOk();
    }

    public function test_soft_deleted_kpi_is_not_visible(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint($this->trashedKpi)
        )->assertNotFound();

        $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 4);
    }

    public function test_superadmin_sees_all_active_definitions_without_organizational_values(): void
    {
        $this->apiAs($this->superAdmin);

        $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 7);

        $this->getJson(
            $this->endpoint($this->foreignKpi)
        )
            ->assertOk()
            ->assertJsonPath('data.value', null)
            ->assertJsonPath('data.status', 'neutral');

        $this->getJson(
            $this->endpoint($this->globalLta)
        )
            ->assertOk()
            ->assertJsonPath('data.value', null)
            ->assertJsonPath('data.target_value', 0)
            ->assertJsonPath('data.status', 'neutral');
    }

    public function test_global_definition_returns_only_own_organizations_period_value(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint($this->globalLta)
        )
            ->assertOk()
            ->assertJsonPath('data.value', 2);

        $this->apiAs($this->ownerB);

        $this->getJson(
            $this->endpoint($this->globalLta)
        )
            ->assertOk()
            ->assertJsonPath('data.value', 99);
    }

    public function test_forged_owner_query_cannot_switch_organizational_values(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                $this->globalLta,
                '?month=11&year=2026&user_id='
                    .$this->ownerB->id
            )
        )
            ->assertOk()
            ->assertJsonPath('data.value', 2)
            ->assertJsonPath('data.target_value', 2);
    }

    public function test_foreign_value_under_own_kpi_is_not_exposed(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint($this->orgNearMiss)
        )
            ->assertOk()
            ->assertJsonPath('data.value', 4);
    }

    public function test_period_override_uses_correct_owner_and_most_recent_period(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                $this->globalLta,
                '?month=11&year=2026'
            )
        )
            ->assertOk()
            ->assertJsonPath('data.target_value', 2)
            ->assertJsonPath('data.warning_offset', 0.5)
            ->assertJsonPath('data.status', 'success');
    }

    public function test_latest_applicable_target_override_wins_regardless_of_insert_order(): void
    {
        /*
         * Insert intentionally out of chronological order.
         * An older record must not win merely because it was
         * inserted first or has a later ID.
         */
        $this->newOverride(
            $this->orgQuality,
            $this->ownerA,
            12,
            2025,
            10,
            4
        );

        $this->newOverride(
            $this->orgQuality,
            $this->ownerA,
            10,
            2026,
            90,
            2
        );

        $this->newOverride(
            $this->orgQuality,
            $this->ownerA,
            2,
            2026,
            30,
            7
        );

        /* Future target must also be excluded. */
        $this->newOverride(
            $this->orgQuality,
            $this->ownerA,
            12,
            2026,
            200,
            11
        );

        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                $this->orgQuality,
                '?month=11&year=2026'
            )
        )
            ->assertOk()
            ->assertJsonPath('data.target_value', 90)
            ->assertJsonPath('data.warning_offset', 2);

        $this->getJson(
            $this->endpoint(
                null,
                '?month=11&year=2026&category=Kvaliteta'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.target_value', 90)
            ->assertJsonPath('data.0.warning_offset', 2);
    }

    public function test_override_effective_across_new_year_and_ignores_undated_override(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                $this->globalLta,
                '?month=1&year=2026'
            )
        )
            ->assertOk()
            ->assertJsonPath('data.value', 3)
            ->assertJsonPath('data.target_value', 8)
            ->assertJsonPath('data.warning_offset', 2);
    }

    public function test_before_first_override_falls_back_to_default_target(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                $this->globalLta,
                '?month=11&year=2025'
            )
        )
            ->assertOk()
            ->assertJsonPath('data.value', null)
            ->assertJsonPath('data.target_value', 0)
            ->assertJsonPath('data.warning_offset', 1)
            ->assertJsonPath('data.status', 'neutral');
    }

    public function test_higher_better_with_warning_offset_returns_warning(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint($this->orgNearMiss)
        )
            ->assertOk()
            ->assertJsonPath('data.value', 4)
            ->assertJsonPath('data.target_value', 5)
            ->assertJsonPath('data.status', 'warning');
    }

    public function test_target_value_direction_returns_danger_when_outside_tolerance(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint($this->orgHours)
        )
            ->assertOk()
            ->assertJsonPath('data.value', 1110)
            ->assertJsonPath('data.target_value', 1100)
            ->assertJsonPath('data.warning_offset', 5)
            ->assertJsonPath('data.status', 'danger');
    }

    public function test_no_monthly_value_returns_neutral_status(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint($this->orgQuality)
        )
            ->assertOk()
            ->assertJsonPath('data.value', null)
            ->assertJsonPath('data.target_value', 95)
            ->assertJsonPath('data.status', 'neutral');
    }

    public function test_response_uses_strict_field_whitelist_and_hides_internal_fields(): void
    {
        $this->apiAs($this->ownerA);

        $index = $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->json('data.0');

        $show = $this->getJson(
            $this->endpoint($this->globalLta)
        )
            ->assertOk()
            ->json('data');

        $expected = [
            'id',
            'name',
            'category',
            'unit',
            'description',
            'scope',
            'direction',
            'calculation_type',
            'is_active',
            'show_on_dashboard',
            'month',
            'year',
            'value',
            'target_value',
            'warning_offset',
            'status',
        ];

        foreach ([$index, $show] as $data) {
            $this->assertSame(
                $expected,
                array_keys($data)
            );

            foreach ([
                'user_id',
                'source_key',
                'formula_text',
                'slug',
                'deleted_at',
                'kpi_values',
                'targetOverrides',
                'source_label',
                'note',
                'owner_id',
                'created_at',
            ] as $private) {
                $this->assertArrayNotHasKey(
                    $private,
                    $data
                );
            }
        }
    }

    public function test_default_period_is_current_zagreb_month(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath('meta.month', 11)
            ->assertJsonPath('meta.year', 2026)
            ->assertJsonPath('data.0.month', 11)
            ->assertJsonPath('data.0.year', 2026);
    }

    public function test_search_and_category_filters_remain_tenant_scoped(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                null,
                '?search=accident'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->globalLta->id
            );

        $this->getJson(
            $this->endpoint(
                null,
                '?search=Other%20Tenant%20Secret'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson(
            $this->endpoint(
                null,
                '?category=Kvaliteta'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->orgQuality->id
            );
    }

    public function test_calculation_type_filter_is_tenant_scoped(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                null,
                '?calculation_type=automatic'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getJson(
            $this->endpoint(
                null,
                '?calculation_type=manual'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_boolean_filters_include_explicit_false(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                null,
                '?is_active=0'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->orgQuality->id
            );

        $this->getJson(
            $this->endpoint(
                null,
                '?show_on_dashboard=0'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->orgQuality->id
            );
    }

    public function test_sorting_and_pagination_are_consistent(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                null,
                '?sort=name&direction=desc&per_page=1&page=2'
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath(
                'data.0.name',
                'Quality Score A'
            );
    }

    public function test_default_sort_is_sort_order_ascending(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint()
        )
            ->assertOk()
            ->assertJsonPath(
                'data.0.id',
                $this->globalLta->id
            )
            ->assertJsonPath(
                'data.1.id',
                $this->orgNearMiss->id
            )
            ->assertJsonPath(
                'data.2.id',
                $this->orgQuality->id
            )
            ->assertJsonPath(
                'data.3.id',
                $this->orgHours->id
            );
    }

    public function test_invalid_index_parameters_return_validation_errors(): void
    {
        $this->apiAs($this->ownerA);

        foreach ([
            ['month=0', 'month'],
            ['month=13', 'month'],
            ['year=1999', 'year'],
            ['year=2101', 'year'],
            ['per_page=101', 'per_page'],
            ['page=-1', 'page'],
            ['sort=user_id', 'sort'],
            ['direction=sideways', 'direction'],
            ['calculation_type=other', 'calculation_type'],
            ['is_active=maybe', 'is_active'],
            ['show_on_dashboard=2', 'show_on_dashboard'],
            [
                'search='.str_repeat('x', 201),
                'search',
            ],
        ] as [$query, $field]) {
            $this->getJson(
                $this->endpoint(null, '?'.$query)
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_invalid_show_period_parameters_return_validation_errors(): void
    {
        $this->apiAs($this->ownerA);

        foreach ([
            ['?month=0', 'month'],
            ['?month=13', 'month'],
            ['?year=1999', 'year'],
            ['?year=2101', 'year'],
        ] as [$query, $field]) {
            $this->getJson(
                $this->endpoint(
                    $this->globalLta,
                    $query
                )
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_empty_optional_parameters_use_defaults(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            $this->endpoint(
                null,
                '?month=&year=&search=&category=&calculation_type=&sort=&direction=&per_page='
            )
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.month', 11)
            ->assertJsonPath('meta.year', 2026);
    }

    public function test_unknown_and_non_numeric_kpi_id_return_not_found(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/kpis/999999999'
        )->assertNotFound();

        $this->getJson(
            '/api/v1/kpis/not-a-number'
        )->assertNotFound();
    }

    public function test_write_methods_are_not_registered(): void
    {
        $this->apiAs($this->ownerA);

        $this->postJson(
            $this->endpoint(),
            []
        )->assertMethodNotAllowed();

        $this->patchJson(
            $this->endpoint($this->globalLta),
            []
        )->assertMethodNotAllowed();

        $this->deleteJson(
            $this->endpoint($this->globalLta)
        )->assertMethodNotAllowed();
    }
}
