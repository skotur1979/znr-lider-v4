<?php

namespace Tests\Feature;

use App\Mail\ObservationNotificationMail;
use App\Models\QrCode;
use App\Models\User;
use App\Services\QrCodeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Public Observations QR HTTP and QR ownership tests.
 * Only an isolated, in-memory SQLite database is permitted.
 */
class ObservationsQrSecurityTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private QrCode $qrA;

    private QrCode $qrB;

    protected function setUp(): void
    {
        parent::setUp();

        // Guard MUST run before any schema or data changes.
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'Observations QR tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Mail::fake();
        Storage::fake('public');
        Storage::fake('local');

        $this->createMinimalSchema();

        $this->ownerA = $this->createOwner('A');
        $this->ownerB = $this->createOwner('B');

        $qrService = app(QrCodeService::class);
        $this->qrA = $qrService->getOrCreateForObservationOwner($this->ownerA, $this->ownerA);
        $this->qrB = $qrService->getOrCreateForObservationOwner($this->ownerB, $this->ownerB);
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('observations');
        Schema::dropIfExists('qr_codes');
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

        Schema::create('qr_codes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('type', 50);
            $table->string('qrable_type')->nullable();
            $table->unsignedBigInteger('qrable_id')->nullable();
            $table->string('token', 64)->unique();
            $table->string('name')->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('scan_count')->default(0);
            $table->timestamp('last_scanned_at')->nullable();
            $table->timestamps();
            $table->unique(['type', 'qrable_type', 'qrable_id'], 'qr_codes_subject_unique');
        });

        Schema::create('observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('source', 50)->default('internal');
            $table->unsignedBigInteger('source_qr_code_id')->nullable();
            $table->date('incident_date');
            $table->string('observation_type', 191)->default('Negative Observation');
            $table->string('priority')->nullable();
            $table->string('location');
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
            $table->string('picture_path', 191)->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // Observation's activity-log trait can write to this table on create.
        Schema::create('activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('module')->nullable();
            $table->string('action')->nullable();
            $table->string('record_type')->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamps();
        });
    }

    private function createOwner(string $suffix): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'QR Test Organization '.$suffix,
            'email' => 'qr-test-'.$suffix.'@example.test',
            'password' => 'unused-in-public-tests',
            'role' => 'org_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['observations']),
        ]);

        return User::query()->findOrFail($id);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_replace([
            'incident_date' => now()->toDateString(),
            'observation_type' => 'Negative Observation',
            'priority' => 'medium',
            'location' => 'Production',
            'potential_incident_type' => 'Other',
            'item' => 'QR security test observation',
            'action' => 'Review the reported hazard',
            'reporter_contact' => 'Test reporter',
        ], $overrides);
    }

    private function formUrl(QrCode $qrCode): string
    {
        return route('public.observation.show', ['token' => $qrCode->token]);
    }

    public function test_valid_public_form_can_be_opened_and_counts_scan(): void
    {
        $this->get($this->formUrl($this->qrA))->assertOk();

        $this->assertSame(1, $this->qrA->fresh()->scan_count);
    }

    public function test_unknown_token_is_rejected(): void
    {
        $this->get(route('public.observation.show', ['token' => str_repeat('z', 64)]))
            ->assertNotFound();
    }

    public function test_disabled_qr_rejects_get_and_post(): void
    {
        app(QrCodeService::class)->deactivate($this->qrA);

        $this->get($this->formUrl($this->qrA))->assertNotFound();
        $this->post($this->formUrl($this->qrA), $this->validPayload())
            ->assertNotFound();
        $this->assertDatabaseCount('observations', 0);
    }

    public function test_regeneration_revokes_old_token(): void
    {
        $oldToken = $this->qrA->token;
        app(QrCodeService::class)->regenerate($this->qrA);

        $this->get(route('public.observation.show', ['token' => $oldToken]))
            ->assertNotFound();
        $this->get($this->formUrl($this->qrA))->assertOk();
    }

    public function test_inactive_organization_cannot_accept_reports(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);

        $this->get($this->formUrl($this->qrA))->assertNotFound();
        $this->post($this->formUrl($this->qrA), $this->validPayload())
            ->assertNotFound();
        $this->assertDatabaseCount('observations', 0);
    }

    public function test_disabled_observations_module_cannot_accept_reports(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)
            ->update(['quick_actions' => json_encode([])]);

        $this->post($this->formUrl($this->qrA), $this->validPayload())
            ->assertNotFound();
        $this->assertDatabaseCount('observations', 0);
    }

    public function test_forged_ownership_and_workflow_fields_are_ignored(): void
    {
        $payload = $this->validPayload([
            'user_id' => $this->ownerB->id,
            'source' => 'internal',
            'source_qr_code_id' => $this->qrB->id,
            'status' => 'Complete',
            'completed_at' => now()->toDateTimeString(),
            'responsible_user_id' => $this->ownerB->id,
            'responsible' => 'Other tenant',
            'target_date' => now()->addDays(7)->toDateString(),
            'notification_emails' => ['attacker@example.test'],
        ]);

        $this->post($this->formUrl($this->qrA), $payload)
            ->assertRedirect(route('public.observation.success', ['token' => $this->qrA->token]));

        $this->assertDatabaseHas('observations', [
            'user_id' => $this->ownerA->id,
            'source' => 'qr_public',
            'source_qr_code_id' => $this->qrA->id,
            'status' => 'Not started',
            'responsible_user_id' => null,
            'responsible' => null,
            'target_date' => null,
            'completed_at' => null,
        ]);
        $this->assertDatabaseCount('observations', 1);
    }

    public function test_different_tokens_create_reports_for_different_owners(): void
    {
        $this->post($this->formUrl($this->qrA), $this->validPayload(['item' => 'Report A']))
            ->assertRedirect();
        $this->post($this->formUrl($this->qrB), $this->validPayload(['item' => 'Report B']))
            ->assertRedirect();

        $this->assertDatabaseHas('observations', [
            'user_id' => $this->ownerA->id,
            'source_qr_code_id' => $this->qrA->id,
            'item' => 'Report A',
        ]);
        $this->assertDatabaseHas('observations', [
            'user_id' => $this->ownerB->id,
            'source_qr_code_id' => $this->qrB->id,
            'item' => 'Report B',
        ]);
        $this->assertDatabaseCount('observations', 2);
    }

    public function test_invalid_type_priority_and_future_date_are_rejected(): void
    {
        $this->from($this->formUrl($this->qrA))
            ->post($this->formUrl($this->qrA), $this->validPayload([
                'incident_date' => now()->addDay()->toDateString(),
                'observation_type' => 'Unknown Type',
                'priority' => 'invalid-priority',
            ]))
            ->assertRedirect($this->formUrl($this->qrA))
            ->assertSessionHasErrors(['incident_date', 'observation_type', 'priority']);

        $this->assertDatabaseCount('observations', 0);
    }

    public function test_honeypot_rejects_automated_submission(): void
    {
        $this->from($this->formUrl($this->qrA))
            ->post($this->formUrl($this->qrA), $this->validPayload([
                'website' => 'spam',
            ]))
            ->assertSessionHasErrors('website');

        $this->assertDatabaseCount('observations', 0);
    }

    public function test_non_image_attachment_is_rejected_without_storage(): void
    {
        $this->from($this->formUrl($this->qrA))
            ->post($this->formUrl($this->qrA), $this->validPayload([
                'picture' => UploadedFile::fake()->create('document.pdf', 10, 'application/pdf'),
            ]))
            ->assertSessionHasErrors('picture');

        $this->assertDatabaseCount('observations', 0);
        $this->assertSame([], Storage::disk('public')->allFiles('observations'));
    }

    public function test_high_priority_sends_mail_to_organization_owner_only(): void
    {
        $this->post($this->formUrl($this->qrA), $this->validPayload([
            'priority' => 'high',
        ]))->assertRedirect();

        Mail::assertSent(ObservationNotificationMail::class, 1);
        Mail::assertSent(ObservationNotificationMail::class, function ($mail): bool {
            return $mail->hasTo($this->ownerA->email)
                && ! $mail->hasTo($this->ownerB->email);
        });
    }

    public function test_observation_qr_is_reused_and_mismatched_owner_is_blocked(): void
    {
        $service = app(QrCodeService::class);
        $again = $service->getOrCreateForObservationOwner($this->ownerA, $this->ownerA);

        $this->assertSame($this->qrA->id, $again->id);
        $this->assertDatabaseCount('qr_codes', 2);

        DB::table('qr_codes')->where('id', $this->qrA->id)
            ->update(['owner_id' => $this->ownerB->id]);

        $this->expectException(RuntimeException::class);
        $service->getOrCreateForObservationOwner($this->ownerA, $this->ownerA);
    }

    public function test_failed_qr_creation_removes_private_photo(): void
    {
        \App\Models\Observation::creating(
            function (): void {
                throw new RuntimeException(
                    'Simulated observation creation failure'
                );
            }
        );

        $this->withoutExceptionHandling();

        try {
            $this->post(
                $this->formUrl($this->qrA),
                $this->validPayload([
                    'item' => 'Failed QR photo test',
                    'picture' => UploadedFile::fake()->image('failed.png'),
                ])
            );

            $this->fail('Expected QR creation failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Simulated observation creation failure',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('observations', 0);

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles('observations')
        );

        $this->assertSame(
            [],
            Storage::disk('public')->allFiles('observations')
        );
    }

    public function test_public_qr_photo_is_stored_privately(): void
    {
        $this->post(
            $this->formUrl($this->qrA),
            $this->validPayload([
                'item' => 'QR private photo test',
                'picture' => UploadedFile::fake()->image('qr-photo.png'),
            ])
        )->assertRedirect(
            route('public.observation.success', [
                'token' => $this->qrA->token,
            ])
        );

        $record = DB::table('observations')
            ->where('item', 'QR private photo test')
            ->first();

        $this->assertNotNull($record);

        $this->assertSame(
            (int) $this->ownerA->id,
            (int) $record->user_id
        );

        $this->assertSame('qr_public', $record->source);

        $this->assertStringStartsWith(
            'observations/',
            $record->picture_path
        );

        Storage::disk('local')
            ->assertExists($record->picture_path);

        Storage::disk('public')
            ->assertMissing($record->picture_path);
    }
}
