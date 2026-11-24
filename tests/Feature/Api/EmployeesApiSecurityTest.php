<?php

namespace Tests\Feature\Api;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/**
 * Security/HTTP contract tests only.
 *
 * Uses deliberately minimal tables in a PRIVATE, IN-MEMORY SQLite database.
 * Does not use RefreshDatabase and does not touch the development MySQL DB.
 */
class EmployeesApiSecurityTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private User $memberA;

    private User $superAdmin;

    private Employee $employeeA1;

    private Employee $employeeA2;

    private Employee $employeeB;

    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // This check MUST occur before any database schema changes.
        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'Employees API security tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        $this->createMinimalTestSchema();

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');
        $this->memberA = $this->newUser(
            'org_user',
            $this->ownerA,
            ['employees' => ['view']]
        );
        $this->superAdmin = $this->newUser('super_admin');

        $this->employeeA1 = $this->newEmployee($this->ownerA, 'Alpha Worker');
        $this->employeeA2 = $this->newEmployee($this->ownerA, 'Zulu Worker');
        $this->employeeB = $this->newEmployee($this->ownerB, 'Other Tenant Worker');
    }

    private function createMinimalTestSchema(): void
    {
        Schema::dropIfExists('employees');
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

        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('name');
            $table->string('job_title')->nullable();
            $table->string('workplace')->nullable();
            $table->string('organization_unit')->nullable();
            $table->string('contract_type')->nullable();

            foreach ([
                'employeed_at',
                'contract_ended_at',
                'medical_examination_valid_from',
                'medical_examination_valid_until',
                'occupational_safety_valid_from',
                'fire_protection_valid_from',
                'fire_protection_statement_at',
                'evacuation_valid_from',
                'first_aid_valid_from',
                'first_aid_valid_until',
                'toxicology_valid_from',
                'toxicology_valid_until',
                'handling_flammable_materials_valid_from',
                'handling_flammable_materials_valid_until',
                'employers_authorization_valid_from',
                'employers_authorization_valid_until',
            ] as $dateColumn) {
                $table->date($dateColumn)->nullable();
            }

            // Personal/private attributes deliberately present in fixture,
            // so that response whitelist tests can detect unintended exposure.
            $table->string('OIB')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->string('name_of_parents')->nullable();
            $table->text('pdf')->nullable();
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
            'name' => 'API Test User '.$number,
            'email' => 'api-test-'.$number.'@example.test',
            'password' => 'unused-in-api-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => $active,
            'quick_actions' => json_encode(['employees']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),
        ]);

        return User::query()->findOrFail($id);
    }

    private function newEmployee(User $owner, string $name): Employee
    {
        $id = DB::table('employees')->insertGetId([
            'user_id' => $owner->id,
            'name' => $name,
            'job_title' => 'Operator',
            'workplace' => 'Production',
            'organization_unit' => 'Manufacturing',
            'employeed_at' => '2026-01-01',
            'medical_examination_valid_until' => '2027-01-01',
            'OIB' => '12345678901',
            'email' => 'private@example.test',
            'phone' => 'PRIVATE',
            'address' => 'PRIVATE',
            'name_of_parents' => 'PRIVATE',
            'pdf' => json_encode(['private/document.pdf']),
        ]);

        return Employee::query()->findOrFail($id);
    }

    private function apiAs(User $user, array $abilities = ['api:read']): void
    {
        Sanctum::actingAs($user, $abilities);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/employees')->assertUnauthorized();
    }

    public function test_token_without_read_ability_is_rejected(): void
    {
        $this->apiAs($this->ownerA, []);
        $this->getJson('/api/v1/employees')->assertForbidden();
    }

    public function test_user_without_employees_view_is_rejected(): void
    {
        DB::table('users')->where('id', $this->memberA->id)
            ->update(['module_permissions' => json_encode(['employees' => []])]);

        $this->apiAs($this->memberA->fresh());
        $this->getJson('/api/v1/employees')->assertForbidden();
    }

    public function test_disabled_module_is_rejected_even_with_view_permission(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['quick_actions' => json_encode([])]);

        $this->apiAs($this->memberA->fresh());
        $this->getJson('/api/v1/employees')->assertForbidden();
    }

    public function test_inactive_user_is_rejected(): void
    {
        DB::table('users')->where('id', $this->memberA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());
        $this->getJson('/api/v1/employees')->assertForbidden();
    }

    public function test_inactive_parent_blocks_its_subuser(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);

        $this->apiAs($this->memberA->fresh());
        $this->getJson('/api/v1/employees')->assertForbidden();
    }

    public function test_organization_admin_sees_only_own_employees(): void
    {
        $this->apiAs($this->ownerA);

        $response = $this->getJson('/api/v1/employees');
        $response->assertOk()->assertJsonPath('meta.total', 2);

        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($this->employeeA1->id, $ids);
        $this->assertContains($this->employeeA2->id, $ids);
        $this->assertNotContains($this->employeeB->id, $ids);
    }

    public function test_subuser_sees_its_parent_organization_employees(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson('/api/v1/employees')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_other_tenant_record_is_404_for_direct_url(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson('/api/v1/employees/'.$this->employeeB->id)
            ->assertNotFound();
    }

    public function test_own_record_is_accessible_by_direct_url(): void
    {
        $this->apiAs($this->memberA);

        $this->getJson('/api/v1/employees/'.$this->employeeA1->id)
            ->assertOk()
            ->assertJsonPath('data.id', $this->employeeA1->id);
    }

    public function test_soft_deleted_employee_is_not_visible(): void
    {
        DB::table('employees')->where('id', $this->employeeA1->id)
            ->update(['deleted_at' => now()]);

        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/employees/'.$this->employeeA1->id)
            ->assertNotFound();
        $this->getJson('/api/v1/employees')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
    }

    public function test_superadmin_sees_both_organizations(): void
    {
        $this->apiAs($this->superAdmin);

        $this->getJson('/api/v1/employees')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/v1/employees/'.$this->employeeB->id)
            ->assertOk();
    }

    public function test_private_fields_are_never_returned(): void
    {
        $this->apiAs($this->ownerA);

        $index = $this->getJson('/api/v1/employees')->assertOk()->json('data.0');
        $show = $this->getJson('/api/v1/employees/'.$this->employeeA1->id)
            ->assertOk()->json('data');

        foreach ([$index, $show] as $data) {
            foreach (['OIB', 'oib', 'email', 'phone', 'address', 'name_of_parents', 'pdf'] as $field) {
                $this->assertArrayNotHasKey($field, $data);
            }
        }
    }

    public function test_pagination_and_sorting_are_consistent(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/employees?sort=name&direction=desc&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('data.0.id', $this->employeeA1->id);
    }

    public function test_search_is_limited_to_current_tenant(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/employees?search=Alpha')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->employeeA1->id);

        $this->getJson('/api/v1/employees?search=Other')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_invalid_query_parameters_are_rejected(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/employees?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');

        $this->getJson('/api/v1/employees?sort=OIB')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sort');

        $this->getJson('/api/v1/employees?page=-1')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('page');
    }

    public function test_empty_optional_parameters_use_safe_defaults(): void
    {
        $this->apiAs($this->ownerA);

        $this->getJson('/api/v1/employees?sort=&direction=&per_page=')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.total', 2);
    }
}
