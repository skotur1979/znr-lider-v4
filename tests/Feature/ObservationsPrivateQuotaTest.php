<?php

namespace Tests\Feature;

use App\Services\StorageQuotaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Test only against an isolated SQLite in-memory database and fake disks.
 * These tests must never touch a real organization's files or database.
 */
class ObservationsPrivateQuotaTest extends TestCase
{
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
                'Observations quota tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Storage::fake('local');
        Storage::fake('public');

        Schema::dropIfExists('observations');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_user_id')->nullable();
            $table->unsignedBigInteger('storage_quota_mb')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('picture_path')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        DB::table('users')->insert([
            ['id' => 10, 'parent_user_id' => null, 'storage_quota_mb' => 20480],
            ['id' => 11, 'parent_user_id' => 10, 'storage_quota_mb' => null],
            ['id' => 20, 'parent_user_id' => null, 'storage_quota_mb' => 20480],
        ]);
    }

    private function addObservation(int $userId, string $storedPath, bool $trashed = false): void
    {
        DB::table('observations')->insert([
            'user_id' => $userId,
            'picture_path' => $storedPath,
            'deleted_at' => $trashed ? now() : null,
        ]);
    }

    private function putMb(string $disk, string $path, int $sizeMb): void
    {
        Storage::disk($disk)->put(
            $path,
            str_repeat('x', $sizeMb * 1024 * 1024)
        );
    }

    private function used(): float
    {
        return app(StorageQuotaService::class)->usedMbForOwner(10);
    }

    public function test_private_observation_photo_counts_towards_quota(): void
    {
        $this->addObservation(10, 'observations/private.jpg');
        $this->putMb('local', 'observations/private.jpg', 2);

        $this->assertSame(2.0, $this->used());
    }

    public function test_legacy_public_observation_photo_still_counts(): void
    {
        $this->addObservation(10, '/storage/observations/legacy.jpg');
        $this->putMb('public', 'observations/legacy.jpg', 3);

        $this->assertSame(3.0, $this->used());
    }

    public function test_private_copy_takes_priority_without_double_counting_public_copy(): void
    {
        $this->addObservation(10, 'observations/both.jpg');
        $this->putMb('local', 'observations/both.jpg', 2);
        $this->putMb('public', 'observations/both.jpg', 4);

        $this->assertSame(2.0, $this->used());
    }

    public function test_subuser_files_count_but_other_organization_files_do_not(): void
    {
        $this->addObservation(11, 'observations/member.jpg');
        $this->putMb('local', 'observations/member.jpg', 1);

        $this->addObservation(20, 'observations/foreign.jpg');
        $this->putMb('local', 'observations/foreign.jpg', 3);

        $this->assertSame(1.0, $this->used());
    }

    public function test_unsafe_stored_paths_do_not_count(): void
    {
        $this->addObservation(10, 'observations/../outside.jpg');
        $this->putMb('public', 'outside.jpg', 2);

        $this->assertSame(0.0, $this->used());
    }

    public function test_soft_deleted_observation_photo_still_counts_until_file_removed(): void
    {
        $this->addObservation(10, 'observations/trashed.jpg', true);
        $this->putMb('local', 'observations/trashed.jpg', 1);

        $this->assertSame(1.0, $this->used());
    }
}
