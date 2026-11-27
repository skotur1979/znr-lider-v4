<?php

namespace Tests\Feature\Api;

use App\Models\Observation;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Read-only Observations API security and HTTP contract tests.
 * Uses only a PRIVATE SQLite :memory: database.
 */
class ObservationsApiSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;

    private Observation $observationA1;
    private Observation $observationA2;
    private Observation $observationB;

    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // MUST run before any schema change.
        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'Observations API tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        $this->createMinimalTestSchema();

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');

        $this->memberA = $this->newUser(
            'org_user',
            $this->ownerA,
            ['observations' => ['view']]
        );

        $this->superAdmin = $this->newUser('super_admin');

        $this->observationA1 = $this->newObservation(
            $this->ownerA,
            'Loose safety guard on Alpha Press',
            [
                'incident_date' => '2026-10-10',
                'observation_type' => 'Negative Observation',
                'priority' => 'high',
                'location' => 'Production Hall A',
                'action' => 'Replace guard',
                'responsible' => 'Maintenance Lead',
                'target_date' => '2026-12-10',
                'status' => 'Not started',
            ]
        );

        $this->observationA2 = $this->newObservation(
            $this->ownerA,
            'Forklift near miss',
            [
                'incident_date' => '2026-10-20',
                'observation_type' => 'Near Miss',
                'priority' => 'medium',
                'location' => 'Warehouse A',
                'action' => 'Repaint crossing',
                'responsible' => 'Warehouse Supervisor',
                'target_date' => '2026-12-20',
                'status' => 'In progress',
            ]
        );

        $this->observationB = $this->newObservation(
            $this->ownerB,
            'Other Tenant Confidential Hazard',
            [
                'incident_date' => '2026-10-15',
                'observation_type' => 'Negative Observation',
                'priority' => 'critical',
                'location' => 'Other Site',
                'status' => 'Complete',
                'completed_at' => '2026-10-16 12:00:00',
            ]
        );
    }

    private function createMinimalTestSchema(): void
    {
        Schema::dropIfExists('observations');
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

        Schema::create('observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('source', 50)->default('internal');
            $table->unsignedBigInteger('source_qr_code_id')->nullable();
            $table->date('incident_date');
            $table->string('observation_type');
            $table->string('priority')->nullable();
            $table->string('location');
            $table->text('item');
            $table->string('potential_incident_type')->nullable();
            $table->text('action')->nullable();
            $table->string('responsible')->nullable();
            $table->unsignedBigInteger('responsible_user_id')->nullable();
            $table->json('notification_emails')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->date('target_date')->nullable();
            $table->string('status')->default('Not started');
            $table->timestamp('completed_at')->nullable();
            $table->text('comments')->nullable();
            $table->string('reporter_contact')->nullable();
            $table->text('voice_note')->nullable();
            $table->string('picture_path')->nullable();
            $table->date('due_soon_notified_for')->nullable();
            $table->date('overdue_notified_for')->nullable();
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
            'name' => 'Observations API Test User '.$number,
            'email' => 'observations-api-'.$number.'@example.test',
            'password' => 'unused-in-api-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => $active,
            'quick_actions' => json_encode(['observations']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),
        ]);

        return User::query()->findOrFail($id);
    }

    private function newObservation(
        User $owner,
        string $item,
        array $attributes = []
    ): Observation {
        // DB::table bypasses model notifications/events in test setup.
        $data = array_merge([
            'user_id' => $owner->id,
            'source' => 'internal',
            'source_qr_code_id' => 999,
            'incident_date' => '2026-10-01',
            'observation_type' => 'Negative Observation',
            'priority' => 'low',
            'location' => 'Test Location',
            'item' => $item,
            'potential_incident_type' => 'Unsafe condition',
            'action' => 'Test corrective action',
            'responsible' => 'Test Responsible',
            'responsible_user_id' => 999,
            'notification_emails' => json_encode(['private@example.test']),
            'sent_at' => '2026-10-02 08:00:00',
            'target_date' => '2026-12-01',
            'status' => 'Not started',
            'completed_at' => null,
            'comments' => 'Internal closure comments',
            'reporter_contact' => 'PRIVATE CONTACT',
            'voice_note' => 'private/voice-note.mp3',
            'picture_path' => 'private/observation-photo.jpg',
            'due_soon_notified_for' => '2026-11-01',
            'overdue_notified_for' => '2026-11-02',
        ], $attributes);

        $id = DB::table('observations')->insertGetId($data);

        return Observation::query()->findOrFail($id);
    }

    private function apiAs(
        User $user,
        array $abilities = ['api:read']
    ): void {
        Sanctum::actingAs($user, $abilities);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/v1/observations')
            ->assertUnauthorized();

        $this->getJson(
            '/api/v1/observations/'.$this->observationA1->id
        )->assertUnauthorized();
    }

    public function test_token_without_read_ability_is_rejected(): void
    {
        $this->apiAs($this->ownerA, []);

        $this->getJson('/api/v1/observations')
            ->assertForbidden();

        $this->getJson(
            '/api/v1/observations/'.$this->observationA1->id
        )->assertForbidden();
    }

    public function test_subuser_without_view_permission_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'observations' => [],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/observations')
            ->assertForbidden();

        $this->getJson(
            '/api/v1/observations/'.$this->observationA1->id
        )->assertForbidden();
    }

    public function test_create_only_subuser_cannot_read_observations(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'observations' => ['create'],
                ]),
            ]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/observations')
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

        $this->getJson('/api/v1/observations')
            ->assertForbidden();
    }

    public function test_inactive_subuser_is_rejected(): void
    {
        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/observations')
            ->assertForbidden();
    }

    public function test_inactive_parent_blocks_subuser(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());

        $this->getJson('/api/v1/observations')
            ->assertForbidden();
    }

    public function test_organization_admin_sees_only_own_observations(): void
    {
        $this->apiAs($this->ownerA);

        $response = $this->getJson('/api/v1/observations');

        $response->assertOk()
            ->assertJsonPath('meta.total', 2);

        $ids = array_column(
            $response->json('data'),
            'id'
        );

        $this->assertContains($this->observationA1->id, $ids);
        $this->assertContains($this->observationA2->id, $ids);
        $this->assertNotContains($this->observationB->id, $ids);
    }

    public function test_subuser_sees_its_parent_organization_observations(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson('/api/v1/observations')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getJson(
            '/api/v1/observations/'.$this->observationA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $this->observationA1->id
            );
    }

    public function test_foreign_tenant_record_is_not_found_by_direct_url(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson(
            '/api/v1/observations/'.$this->observationB->id
        )->assertNotFound();
    }

    public function test_own_record_returns_expected_dates_and_status(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/observations/'.$this->observationA1->id
        )
            ->assertOk()
            ->assertJsonPath(
                'data.id',
                $this->observationA1->id
            )
            ->assertJsonPath(
                'data.incident_date',
                '2026-10-10'
            )
            ->assertJsonPath(
                'data.target_date',
                '2026-12-10'
            )
            ->assertJsonPath(
                'data.status',
                'Not started'
            )
            ->assertJsonPath(
                'data.completed_at',
                null
            );
    }

    public function test_soft_deleted_observation_is_not_visible(): void
    {
        DB::table('observations')
            ->where('id', $this->observationA1->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/observations/'.$this->observationA1->id
        )->assertNotFound();

        $this->getJson('/api/v1/observations')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_superadmin_sees_all_organizations(): void
    {
        $this->apiAs($this->superAdmin);

        $this->getJson('/api/v1/observations')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->getJson(
            '/api/v1/observations/'.$this->observationB->id
        )->assertOk();
    }

    public function test_response_uses_strict_field_whitelist(): void
    {
        $this->apiAs($this->ownerA);

        $index = $this->getJson('/api/v1/observations')
            ->assertOk()
            ->json('data.0');

        $show = $this->getJson(
            '/api/v1/observations/'.$this->observationA1->id
        )
            ->assertOk()
            ->json('data');

        $expectedKeys = [
            'id',
            'source',
            'incident_date',
            'observation_type',
            'priority',
            'location',
            'item',
            'potential_incident_type',
            'action',
            'responsible',
            'target_date',
            'status',
            'completed_at',
        ];

        foreach ([$index, $show] as $data) {
            $this->assertSame(
                $expectedKeys,
                array_keys($data)
            );

            foreach ([
                'user_id',
                'source_qr_code_id',
                'responsible_user_id',
                'notification_emails',
                'sent_at',
                'reporter_contact',
                'picture_path',
                'voice_note',
                'comments',
                'due_soon_notified_for',
                'overdue_notified_for',
                'deleted_at',
            ] as $privateField) {
                $this->assertArrayNotHasKey(
                    $privateField,
                    $data
                );
            }
        }
    }

    public function test_search_matches_supported_fields_without_crossing_tenants(): void
    {
        $this->apiAs($this->ownerA);

        foreach ([
            'Loose safety guard',
            'Production Hall A',
            'Replace guard',
            'Maintenance Lead',
        ] as $search) {
            $this->getJson(
                '/api/v1/observations?search='
                .rawurlencode($search)
            )
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath(
                    'data.0.id',
                    $this->observationA1->id
                );
        }

        $this->getJson(
            '/api/v1/observations?search=Confidential'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_status_type_and_priority_filters_are_tenant_scoped(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/observations?status=In%20progress'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->observationA2->id
            );

        $this->getJson(
            '/api/v1/observations?observation_type=Near%20Miss'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->observationA2->id
            );

        $this->getJson(
            '/api/v1/observations?priority=high'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->observationA1->id
            );

        $this->getJson(
            '/api/v1/observations?status=Complete'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_date_range_filters_are_inclusive_and_tenant_scoped(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/observations'
            .'?date_from=2026-10-20&date_to=2026-10-20'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->observationA2->id
            );

        $this->getJson(
            '/api/v1/observations'
            .'?date_from=2026-10-11&date_to=2026-10-31'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_sorting_and_pagination_are_consistent(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/observations'
            .'?sort=incident_date&direction=asc&per_page=1&page=2'
        )
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath(
                'data.0.id',
                $this->observationA2->id
            );
    }

    public function test_default_sort_is_incident_date_descending(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/observations')
            ->assertOk()
            ->assertJsonPath(
                'data.0.id',
                $this->observationA2->id
            )
            ->assertJsonPath(
                'data.1.id',
                $this->observationA1->id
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
            ['status=Unknown', 'status'],
            ['observation_type=Unknown', 'observation_type'],
            ['date_from=not-a-date', 'date_from'],
            [
                'date_from=2026-10-20&date_to=2026-10-19',
                'date_to',
            ],
            [
                'search='.str_repeat('x', 201),
                'search',
            ],
            [
                'priority='.str_repeat('x', 51),
                'priority',
            ],
        ] as [$query, $field]) {
            $this->getJson(
                '/api/v1/observations?'.$query
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_empty_optional_parameters_use_defaults(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson(
            '/api/v1/observations'
            .'?search=&status=&sort=&direction=&per_page='
        )
            ->assertOk()
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_write_methods_are_not_registered(): void
    {
        $this->apiAs($this->ownerA);

        $this->postJson(
            '/api/v1/observations',
            []
        )->assertMethodNotAllowed();

        $this->patchJson(
            '/api/v1/observations/'.$this->observationA1->id,
            []
        )->assertMethodNotAllowed();

        $this->deleteJson(
            '/api/v1/observations/'.$this->observationA1->id
        )->assertMethodNotAllowed();
    }
}
