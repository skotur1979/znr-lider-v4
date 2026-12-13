<?php

namespace Tests\Feature;

use App\Filament\Resources\Observations\Pages\CreateObservation;
use App\Models\InspectionFinding;
use App\Models\Observation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * End-to-end Filament/Livewire tests for Inspection Finding -> Observation.
 *
 * Safety: this class works exclusively with SQLite :memory: and fake storage.
 * No migrations or fixtures are executed against a real application database.
 */
class ObservationsInspectionFindingConversionTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private User $memberA;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // NEVER create tables, users or files before checking the test connection.
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'Conversion tests require testing + SQLite :memory:. No data was modified.'
            );
        }

        Mail::fake();
        Storage::fake('public');
        Storage::fake('local');

        $this->createMinimalSchema();

        /*
         * Prepare work locations and the optional observation
         * link using the actual application migrations.
         */
        (require database_path(
            'migrations/2026_12_08_170000_create_work_locations_table.php'
        ))->up();

        (require database_path(
            'migrations/2026_12_10_190000_add_work_location_id_to_observations_table.php'
        ))->up();

        (require database_path(
            'migrations/2026_12_12_113000_add_work_location_id_to_inspections_table.php'
        ))->up();

        $this->ownerA = $this->createUser('org_admin');
        $this->ownerB = $this->createUser('org_admin');
        $this->memberA = $this->createUser(
            'org_user',
            $this->ownerA,
            [
                'observations' => ['view', 'create'],
                'inspections' => ['view', 'update'],
            ]
        );

        Filament::setCurrentPanel('admin');
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('inspection_findings');
        Schema::dropIfExists('inspections');
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('observations');
        Schema::dropIfExists('work_locations');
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
            $table->unsignedBigInteger('storage_quota_mb')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name');
            $table->json('pdf')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('source', 50)->default('internal');
            $table->unsignedBigInteger('source_qr_code_id')->nullable();
            $table->date('incident_date');
            $table->string('observation_type', 191)->default('Negative Observation');
            $table->string('priority')->nullable();
            $table->string('location', 255);
            $table->text('item');
            $table->string('potential_incident_type')->nullable();
            $table->text('action')->nullable();
            $table->string('responsible')->nullable();
            $table->unsignedBigInteger('responsible_user_id')->nullable();
            $table->date('due_soon_notified_for')->nullable();
            $table->date('overdue_notified_for')->nullable();
            $table->json('notification_emails')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->date('target_date')->nullable();
            $table->string('status')->default('Not started');
            $table->timestamp('completed_at')->nullable();
            $table->text('comments')->nullable();
            $table->string('reporter_contact')->nullable();
            $table->text('voice_note')->nullable();
            $table->string('picture_path')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('inspections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('number')->nullable();
            $table->string('inspection_type')->default('general');
            $table->string('title')->nullable();
            $table->string('location')->nullable();
            $table->date('performed_at')->nullable();
            $table->string('performed_by')->nullable();
            $table->string('status')->nullable();
            $table->string('overall_status')->nullable();
            $table->integer('five_s_score')->nullable();
            $table->text('description')->nullable();
            $table->text('conclusion')->nullable();
            $table->json('attachments')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('inspection_findings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inspection_id');
            $table->string('category')->nullable();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->string('finding_status')->nullable();
            $table->string('workflow_status')->default('open');
            $table->boolean('action_required')->default(true);
            $table->string('responsible_person')->nullable();
            $table->date('due_date')->nullable();
            $table->string('photo_path')->nullable();
            $table->unsignedBigInteger('observation_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();
        });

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
            $table->string('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamps();
        });
    }

    private function createUser(
        string $role,
        ?User $parent = null,
        ?array $permissions = null
    ): User {
        $number = ++$this->sequence;

        $id = DB::table('users')->insertGetId([
            'parent_user_id' => $parent?->id,
            'name' => 'Conversion Test User '.$number,
            'email' => 'conversion-user-'.$number.'@example.test',
            'password' => 'unused-in-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['observations', 'inspections']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),
        ]);

        return User::query()->findOrFail($id);
    }

    private function createFinding(User $owner, ?string $photoPath = null): InspectionFinding
    {
        $number = ++$this->sequence;

        // Direct DB fixtures prevent the Inspection::saved 5S hook from
        // needing unrelated zones/answers tables in this minimal schema.
        $inspectionId = DB::table('inspections')->insertGetId([
            'user_id' => $owner->id,
            'number' => 'TEST-INS-'.$number,
            'inspection_type' => 'general',
            'title' => 'Conversion test inspection',
            'location' => 'Production',
            'performed_at' => now()->toDateString(),
        ]);

        $findingId = DB::table('inspection_findings')->insertGetId([
            'inspection_id' => $inspectionId,
            'category' => 'Other',
            'title' => 'Unresolved finding',
            'description' => 'Corrective action needed',
            'workflow_status' => 'open',
            'photo_path' => $photoPath,
        ]);

        return InspectionFinding::query()->findOrFail($findingId);
    }

    private function createWorkLocationFixture(
        User $owner,
        string $status = 'active'
    ): int {

        return (int) DB::table('work_locations')
            ->insertGetId([
                'user_id' => $owner->id,
                'name' => 'Conversion test location ' . (++$this->sequence),
                'type' => 'site',
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function linkFindingInspectionToLocation(
        InspectionFinding $finding,
        int $locationId
    ): void {

        DB::table('inspections')
            ->where('id', $finding->inspection_id)
            ->update([
                'work_location_id' => $locationId,
            ]);
    }

    private function enableWorkLocationsForOwnerA(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update([
                'quick_actions' => json_encode([
                    'observations',
                    'inspections',
                    'work_locations',
                ]),
            ]);

        $this->ownerA = $this->ownerA->fresh();
    }

    private function formData(string $item, array $overrides = []): array
    {
        return array_replace([
            'incident_date' => now()->toDateString(),
            'observation_type' => 'Negative Observation',
            'priority' => 'medium',
            'location' => 'Production',
            'potential_incident_type' => 'Other',
            'item' => $item,
            'action' => 'Correction required',
            'status' => 'Not started',
            'notification_emails' => [],
        ], $overrides);
    }

    private function sourcePhoto(string $name = 'finding-source.png', string $disk = 'public'): array
    {
        $path = 'inspection-findings/'.$name;
        $upload = UploadedFile::fake()->image($name);
        $bytes = file_get_contents($upload->getRealPath());

        $this->assertIsString($bytes);
        Storage::disk($disk)->put($path, $bytes);

        return [$path, $bytes];
    }

    public function test_creating_from_own_finding_links_records_without_photo(): void
    {
        $finding = $this->createFinding($this->ownerA);
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
            ->test(CreateObservation::class)
            ->assertSet('validatedInspectionFindingId', $finding->id)
            ->fillForm($this->formData('Linked finding without photo'))
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Linked finding without photo')
            ->firstOrFail();

        $this->assertSame($this->ownerA->id, $observation->user_id);
        $this->assertNull($observation->picture_path);
        $this->assertSame($observation->id, $finding->fresh()->observation_id);
        $this->assertSame('converted_to_observation', $finding->fresh()->workflow_status);
    }

    public function test_finding_photo_is_copied_privately_and_original_is_retained(): void
    {
        [$path, $bytes] = $this->sourcePhoto();
        $finding = $this->createFinding($this->ownerA, $path);
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams([
                'inspection_finding_id' => $finding->id,
                'picture_path' => 'observations/forged-url-path.png',
            ])
            ->test(CreateObservation::class)
            ->fillForm($this->formData('Copy finding photo privately'))
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Copy finding photo privately')
            ->firstOrFail();

        $this->assertStringStartsWith('observations/inspection-finding-', $observation->picture_path);
        $this->assertSame($observation->id, $finding->fresh()->observation_id);
        Storage::disk('local')->assertExists($observation->picture_path);
        Storage::disk('public')->assertMissing($observation->picture_path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame($bytes, Storage::disk('local')->get($observation->picture_path));
        $this->assertSame($bytes, Storage::disk('public')->get($path));
    }

    public function test_private_finding_photo_is_copied_and_original_is_retained(): void
    {
        [$path, $bytes] = $this->sourcePhoto('private-source.png', 'local');
        $finding = $this->createFinding($this->ownerA, $path);
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
            ->test(CreateObservation::class)
            ->fillForm($this->formData('Copy private finding photo'))
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Copy private finding photo')
            ->firstOrFail();

        Storage::disk('local')->assertExists($path);
        Storage::disk('local')->assertExists($observation->picture_path);
        Storage::disk('public')->assertMissing($path);
        $this->assertSame($bytes, Storage::disk('local')->get($observation->picture_path));
    }

    public function test_legacy_public_photo_stays_present_after_private_copy(): void
    {
        [$path] = $this->sourcePhoto('legacy-kept.png', 'public');
        $finding = $this->createFinding($this->ownerA, $path);
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
            ->test(CreateObservation::class)
            ->fillForm($this->formData('Copy without moving legacy source'))
            ->call('create')
            ->assertHasNoFormErrors();

        Storage::disk('public')->assertExists($path);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame($path, $finding->fresh()->photo_path);
    }

    public function test_user_uploaded_photo_takes_precedence_over_finding_photo(): void
    {
        [$path] = $this->sourcePhoto();
        $finding = $this->createFinding($this->ownerA, $path);
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
            ->test(CreateObservation::class)
            ->fillForm($this->formData('My own photo takes precedence', [
                'picture_path' => UploadedFile::fake()->image('own-gallery-photo.png'),
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'My own photo takes precedence')
            ->firstOrFail();

        $this->assertStringStartsWith('observations/', $observation->picture_path);
        $this->assertStringNotContainsString('inspection-finding-', $observation->picture_path);
        Storage::disk('local')->assertExists($observation->picture_path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame($observation->id, $finding->fresh()->observation_id);
    }

    public function test_subuser_with_both_module_permissions_can_convert_own_finding(): void
    {
        $finding = $this->createFinding($this->ownerA);
        $this->actingAs($this->memberA);

        Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
            ->test(CreateObservation::class)
            ->fillForm($this->formData('Subuser conversion'))
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()->where('item', 'Subuser conversion')->firstOrFail();
        $this->assertSame($this->ownerA->id, $observation->user_id);
        $this->assertSame($observation->id, $finding->fresh()->observation_id);
    }

    public function test_foreign_tenant_finding_id_is_rejected_at_mount(): void
    {
        $foreign = $this->createFinding($this->ownerB);
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams(['inspection_finding_id' => $foreign->id])
            ->test(CreateObservation::class)
            ->assertNotFound();

        $this->assertDatabaseCount('observations', 0);
        $this->assertNull($foreign->fresh()->observation_id);
    }

    public function test_user_without_inspections_module_access_cannot_convert(): void
    {
        $finding = $this->createFinding($this->ownerA);

        // Modul Nadzori nije ukljucen u granularne dozvole.
        // Pristup modulu kontrolira organizacijski quick_actions.
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update([
                'quick_actions' => json_encode(['observations']),
            ]);

        $this->actingAs($this->memberA->fresh());

        Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
        ])
            ->test(CreateObservation::class)
            ->assertForbidden();

        $this->assertDatabaseCount('observations', 0);
        $this->assertNull($finding->fresh()->observation_id);
    }

    public function test_already_converted_finding_cannot_be_converted_again(): void
    {
        $finding = $this->createFinding($this->ownerA);
        $existingId = DB::table('observations')->insertGetId([
            'user_id' => $this->ownerA->id,
            'incident_date' => now()->toDateString(),
            'observation_type' => 'Negative Observation',
            'location' => 'Production',
            'item' => 'Existing linked observation',
        ]);
        DB::table('inspection_findings')->where('id', $finding->id)->update([
            'observation_id' => $existingId,
            'workflow_status' => 'converted_to_observation',
        ]);
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
            ->test(CreateObservation::class)
            ->assertStatus(409);

        $this->assertDatabaseCount('observations', 1);
        $this->assertSame($existingId, $finding->fresh()->observation_id);
    }

    public function test_full_quota_rejects_copy_and_leaves_finding_unmodified(): void
    {
        [$path] = $this->sourcePhoto();
        $finding = $this->createFinding($this->ownerA, $path);

        DB::table('users')->where('id', $this->ownerA->id)->update([
            'storage_quota_mb' => 1,
        ]);
        $existing = 'observations/full-quota.png';
        Storage::disk('public')->put($existing, str_repeat('x', 1024 * 1024));
        DB::table('observations')->insert([
            'user_id' => $this->ownerA->id,
            'incident_date' => now()->toDateString(),
            'observation_type' => 'Negative Observation',
            'location' => 'Production',
            'item' => 'Existing quota consumer',
            'picture_path' => $existing,
        ]);
        $this->actingAs($this->ownerA->fresh());

        Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
            ->test(CreateObservation::class)
            ->fillForm($this->formData('Rejected over quota'))
            ->call('create')
            ->assertHasFormErrors(['picture_path']);

        $this->assertDatabaseMissing('observations', ['item' => 'Rejected over quota']);
        $this->assertNull($finding->fresh()->observation_id);
        $this->assertSame([], Storage::disk('local')->allFiles('observations'));
        Storage::disk('public')->assertExists($path);
    }

    public function test_invalid_finding_photo_path_is_rejected_without_new_record(): void
    {
        $finding = $this->createFinding($this->ownerA, 'inspection-findings/../outside.png');
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
            ->test(CreateObservation::class)
            ->fillForm($this->formData('Rejected unsafe source path'))
            ->call('create')
            ->assertHasFormErrors(['picture_path']);

        $this->assertDatabaseCount('observations', 0);
        $this->assertNull($finding->fresh()->observation_id);
        $this->assertSame([], Storage::disk('local')->allFiles('observations'));
    }

    public function test_failed_database_insert_rolls_back_and_deletes_copied_photo(): void
    {
        [$path] = $this->sourcePhoto();
        $finding = $this->createFinding($this->ownerA, $path);

        // The trigger fails AFTER the private file copy but BEFORE the DB insert.
        // It intentionally exercises the DB transaction + file cleanup path.
        DB::unprepared(
            "CREATE TRIGGER reject_conversion_insert "
            . "BEFORE INSERT ON observations "
            . "WHEN NEW.item = 'Forced rollback conversion' "
            . "BEGIN SELECT RAISE(FAIL, 'forced conversion test failure'); END"
        );
        $this->actingAs($this->ownerA);

        try {
            Livewire::withQueryParams(['inspection_finding_id' => $finding->id])
                ->test(CreateObservation::class)
                ->fillForm($this->formData('Forced rollback conversion'))
                ->call('create');

            $this->fail('The SQLite trigger did not reject the observation insert.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('forced conversion test failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('observations', 0);
        $this->assertNull($finding->fresh()->observation_id);
        $this->assertSame('open', $finding->fresh()->workflow_status);
        $this->assertSame([], Storage::disk('local')->allFiles('observations'));
        Storage::disk('public')->assertExists($path);
    }

    public function test_finding_photo_is_visible_before_observation_is_created(): void
    {
        [$path] = $this->sourcePhoto('visible-before-save.png');

        $finding = $this->createFinding($this->ownerA, $path);

        $this->actingAs($this->ownerA);

        Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
        ])
            ->test(CreateObservation::class)
            ->assertSee('Fotografija iz nalaza nadzora');

        $this->assertDatabaseCount('observations', 0);

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles('observations')
        );
    }

    public function test_private_finding_photo_preview_is_tenant_scoped(): void
    {
        [$path] = $this->sourcePhoto('private-preview.png', 'local');

        $own = $this->createFinding($this->ownerA, $path);
        $foreign = $this->createFinding($this->ownerB, $path);

        $this->withoutMiddleware(
            \App\Http\Middleware\EnsureLegalAccepted::class
        );

        $this->actingAs($this->ownerA);

        $this->get(route('inspections.findings.photo.preview', [
            'finding' => $own->id,
        ]))->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->get(route('inspections.findings.photo.preview', [
            'finding' => $foreign->id,
        ]))->assertNotFound();

        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_finding_photo_preview_is_tenant_scoped(): void
    {
        [$path] = $this->sourcePhoto('tenant-photo.png');

        $own = $this->createFinding($this->ownerA, $path);
        $foreign = $this->createFinding($this->ownerB, $path);
        // Pravne uvjete testiramo zasebno.
        // Ovdje provjeravamo autorizaciju i tenant izolaciju fotografije.
        $this->withoutMiddleware(
            \App\Http\Middleware\EnsureLegalAccepted::class
        );

        $this->actingAs($this->ownerA);

        $response = $this->get(route('inspections.findings.photo.preview', [
            'finding' => $own->id,
        ]));

        $response
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->get(route('inspections.findings.photo.preview', [
            'finding' => $foreign->id,
        ]))
            ->assertNotFound();
    }

    public function test_conversion_inherits_active_work_location(): void
    {
        $this->enableWorkLocationsForOwnerA();

        $locationId = $this->createWorkLocationFixture(
            $this->ownerA
        );

        $finding = $this->createFinding($this->ownerA);

        $this->linkFindingInspectionToLocation(
            $finding,
            $locationId
        );

        $this->actingAs($this->ownerA);

        Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
        ])
            ->test(CreateObservation::class)
            ->assertSet(
                'validatedWorkLocationId',
                $locationId
            )
            ->fillForm(
                $this->formData('Inherited active location')
            )
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Inherited active location')
            ->firstOrFail();

        $this->assertSame(
            $locationId,
            $observation->work_location_id
        );

        $this->assertSame(
            $this->ownerA->id,
            $observation->user_id
        );

        $this->assertSame(
            $observation->id,
            $finding->fresh()->observation_id
        );

        $this->assertSame(
            'converted_to_observation',
            $finding->fresh()->workflow_status
        );
    }

    public function test_conversion_rejects_foreign_location_and_uses_inspection_location(): void
    {
        $this->enableWorkLocationsForOwnerA();

        $locationId = $this->createWorkLocationFixture(
            $this->ownerA
        );

        $otherOwnLocationId = $this->createWorkLocationFixture(
            $this->ownerA
        );

        $foreignLocationId = $this->createWorkLocationFixture(
            $this->ownerB
        );

        $finding = $this->createFinding($this->ownerA);

        $this->linkFindingInspectionToLocation(
            $finding,
            $locationId
        );

        $this->actingAs($this->ownerA);

        $before = Observation::query()->count();

        /*
         * Test 1:
         * A location belonging to another organization
         * must be rejected during form validation.
         */

        $component = Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
        ])
            ->test(CreateObservation::class)
            ->assertSet(
                'validatedWorkLocationId',
                $locationId
            )
            ->fillForm(
                $this->formData('Forged location conversion')
            );

        $component
            ->set(
                'data.work_location_id',
                $foreignLocationId
            )
            ->call('create')
            ->assertHasErrors([
                'data.work_location_id',
            ]);

        /*
         * The rejected attempt must not create
         * an observation or modify the finding.
         */

        $this->assertSame(
            $before,
            Observation::query()->count()
        );

        $this->assertNull(
            $finding->fresh()->observation_id
        );

        $this->assertSame(
            'open',
            $finding->fresh()->workflow_status
        );

        /*
         * Test 2:
         * A different location from the same
         * organization may pass option validation,
         * but must never override the location
         * inherited from the source inspection.
         */

        $component
            ->set(
                'data.work_location_id',
                $otherOwnLocationId
            )
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Forged location conversion')
            ->firstOrFail();

        $this->assertSame(
            $locationId,
            $observation->work_location_id
        );

        $this->assertNotSame(
            $foreignLocationId,
            $observation->work_location_id
        );

        $this->assertNotSame(
            $otherOwnLocationId,
            $observation->work_location_id
        );

        $this->assertSame(
            $before + 1,
            Observation::query()->count()
        );

        $this->assertSame(
            $observation->id,
            $finding->fresh()->observation_id
        );

        $this->assertSame(
            'converted_to_observation',
            $finding->fresh()->workflow_status
        );

        $this->assertDatabaseHas('inspections', [
            'id' => $finding->inspection_id,
            'work_location_id' => $locationId,
        ]);
    }
    public function test_conversion_without_link_when_location_is_inactive(): void
    {
        $this->enableWorkLocationsForOwnerA();

        $locationId = $this->createWorkLocationFixture(
            $this->ownerA,
            'inactive'
        );

        $finding = $this->createFinding($this->ownerA);

        $this->linkFindingInspectionToLocation(
            $finding,
            $locationId
        );

        $this->actingAs($this->ownerA);

        Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
        ])
            ->test(CreateObservation::class)
            ->assertSet(
                'validatedWorkLocationId',
                null
            )
            ->fillForm(
                $this->formData('Inactive location conversion')
            )
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Inactive location conversion')
            ->firstOrFail();

        $this->assertNull(
            $observation->work_location_id
        );

        $this->assertSame(
            $observation->id,
            $finding->fresh()->observation_id
        );

        $this->assertSame(
            'converted_to_observation',
            $finding->fresh()->workflow_status
        );

        $this->assertDatabaseHas('inspections', [
            'id' => $finding->inspection_id,
            'work_location_id' => $locationId,
        ]);
    }

    public function test_conversion_rechecks_location_availability_before_save(): void
    {
        $this->enableWorkLocationsForOwnerA();

        $locationId = $this->createWorkLocationFixture(
            $this->ownerA
        );

        $finding = $this->createFinding($this->ownerA);

        $this->linkFindingInspectionToLocation(
            $finding,
            $locationId
        );

        $this->actingAs($this->ownerA);

        $component = Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
        ])
            ->test(CreateObservation::class)
            ->assertSet(
                'validatedWorkLocationId',
                $locationId
            )
            ->fillForm(
                $this->formData('Location deactivated before save')
            );

        /*
         * Simulate deactivation after opening
         * the observation form.
         */

        DB::table('work_locations')
            ->where('id', $locationId)
            ->update([
                'status' => 'inactive',
            ]);

        $component
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Location deactivated before save')
            ->firstOrFail();

        $this->assertNull(
            $observation->work_location_id
        );

        $this->assertSame(
            $observation->id,
            $finding->fresh()->observation_id
        );

        $this->assertDatabaseHas('inspections', [
            'id' => $finding->inspection_id,
            'work_location_id' => $locationId,
        ]);
    }

    public function test_conversion_without_link_when_user_cannot_view_locations(): void
    {
        $this->enableWorkLocationsForOwnerA();

        $locationId = $this->createWorkLocationFixture(
            $this->ownerA
        );

        $finding = $this->createFinding($this->ownerA);

        $this->linkFindingInspectionToLocation(
            $finding,
            $locationId
        );

        /*
         * The existing member can create observations
         * and update inspection findings, but has no
         * work location permissions.
         */

        /*
         * Explicitly deny access to work locations,
         * while retaining inspection and observation
         * permissions.
         */

        DB::table('users')
            ->where('id', $this->memberA->id)
            ->update([
                'module_permissions' => json_encode([
                    'observations' => ['view', 'create'],
                    'inspections' => ['view', 'update'],
                    'work_locations' => [],
                ]),
            ]);

        $this->memberA = $this->memberA->fresh();

        $this->actingAs($this->memberA);

        $this->assertFalse(
            \App\Filament\Resources\WorkLocations\WorkLocationResource::canViewAny()
        );

        Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
        ])
            ->test(CreateObservation::class)
            ->assertSet(
                'validatedWorkLocationId',
                null
            )
            ->fillForm(
                $this->formData('Conversion without location permission')
            )
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Conversion without location permission')
            ->firstOrFail();

        $this->assertNull(
            $observation->work_location_id
        );

        $this->assertSame(
            $this->ownerA->id,
            $observation->user_id
        );

        $this->assertSame(
            $observation->id,
            $finding->fresh()->observation_id
        );
    }

    public function test_conversion_rejects_work_location_id_from_url(): void
    {
        $this->enableWorkLocationsForOwnerA();

        $locationId = $this->createWorkLocationFixture(
            $this->ownerA
        );

        $finding = $this->createFinding($this->ownerA);

        $this->linkFindingInspectionToLocation(
            $finding,
            $locationId
        );

        $this->actingAs($this->ownerA);

        $before = Observation::query()->count();

        Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
            'work_location_id' => $locationId,
        ])
            ->test(CreateObservation::class)
            ->assertStatus(404);

        $this->assertSame(
            $before,
            Observation::query()->count()
        );

        $this->assertNull(
            $finding->fresh()->observation_id
        );
    }

    public function test_conversion_uses_current_inspection_location_after_form_opened(): void
    {
        $this->enableWorkLocationsForOwnerA();

        $originalLocationId = $this->createWorkLocationFixture(
            $this->ownerA
        );

        $newLocationId = $this->createWorkLocationFixture(
            $this->ownerA
        );

        $finding = $this->createFinding($this->ownerA);

        $this->linkFindingInspectionToLocation(
            $finding,
            $originalLocationId
        );

        $this->actingAs($this->ownerA);

        $component = Livewire::withQueryParams([
            'inspection_finding_id' => $finding->id,
        ])
            ->test(CreateObservation::class)
            ->assertSet(
                'validatedWorkLocationId',
                $originalLocationId
            )
            ->fillForm(
                $this->formData('Inspection location changed')
            );

        /*
         * Simulate an authorized change of the
         * inspection location in another session.
         */

        $this->linkFindingInspectionToLocation(
            $finding,
            $newLocationId
        );

        $component
            ->call('create')
            ->assertHasNoFormErrors();

        $observation = Observation::query()
            ->where('item', 'Inspection location changed')
            ->firstOrFail();

        $this->assertSame(
            $newLocationId,
            $observation->work_location_id
        );

        $this->assertNotSame(
            $originalLocationId,
            $observation->work_location_id
        );

        $this->assertSame(
            $observation->id,
            $finding->fresh()->observation_id
        );
    }

}
