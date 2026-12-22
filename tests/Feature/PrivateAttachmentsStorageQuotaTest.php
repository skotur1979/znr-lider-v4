<?php

namespace Tests\Feature;

use App\Models\Chemical;
use App\Models\DocumentationItem;
use App\Services\StorageQuotaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class PrivateAttachmentsStorageQuotaTest extends TestCase
{
    private ?string $originalConnection = null;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Testove izvršavamo isključivo
         * u testnom okruženju.
         */
        if (! $this->app->environment('testing')) {
            throw new RuntimeException(
                'Storage quota tests require testing environment.'
            );
        }

        $this->originalConnection =
            config('database.default');

        /*
         * Potpuno zasebna SQLite baza u memoriji.
         *
         * Ne koristimo stvarnu aplikacijsku bazu.
         */
        config([
            'database.connections.storage_quota_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);

        DB::setDefaultConnection(
            'storage_quota_test'
        );

        Schema::clearResolvedInstance(
            'db.schema'
        );

        Schema::create(
            'users',
            function (Blueprint $table): void {
                $table->id();

                $table->unsignedBigInteger(
                    'parent_user_id'
                )->nullable();

                $table->unsignedInteger(
                    'storage_quota_mb'
                )->default(20480);

                $table->timestamps();

                $table->softDeletes();
            }
        );

        Schema::create(
            (new Chemical())->getTable(),
            function (Blueprint $table): void {
                $table->id();

                $table->unsignedBigInteger(
                    'user_id'
                );

                $table->string(
                    'product_name'
                );

                $table->text(
                    'attachments'
                )->nullable();

                $table->timestamps();

                $table->softDeletes();
            }
        );

        Schema::create(
            (new DocumentationItem())->getTable(),
            function (Blueprint $table): void {
                $table->id();

                $table->unsignedBigInteger(
                    'user_id'
                );

                $table->text(
                    'prilozi'
                )->nullable();

                $table->timestamps();

                $table->softDeletes();
            }
        );

        DB::table('users')->insert([
            [
                'id' => 10,
                'parent_user_id' => null,
                'storage_quota_mb' => 20480,
            ],
            [
                'id' => 11,
                'parent_user_id' => 10,
                'storage_quota_mb' => 20480,
            ],
            [
                'id' => 20,
                'parent_user_id' => null,
                'storage_quota_mb' => 20480,
            ],
        ]);

        Storage::fake('local');

        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        if ($this->originalConnection !== null) {
            DB::purge(
                'storage_quota_test'
            );

            DB::setDefaultConnection(
                $this->originalConnection
            );

            Schema::clearResolvedInstance(
                'db.schema'
            );
        }

        parent::tearDown();
    }

    private function putFile(
        string $disk,
        string $path,
        int $mb
    ): void {
        Storage::disk($disk)->put(
            $path,
            str_repeat(
                'x',
                $mb * 1024 * 1024
            )
        );
    }

    private function chemical(
        int $userId,
        array $attachments,
        bool $archived = false
    ): void {
        DB::table(
            (new Chemical())->getTable()
        )->insert([
            'user_id' => $userId,

            'product_name' =>
                'Test kemikalija',

            'attachments' => json_encode(
                $attachments
            ),

            'deleted_at' =>
                $archived
                    ? now()
                    : null,

            'created_at' => now(),

            'updated_at' => now(),
        ]);
    }

    private function documentation(
        int $userId,
        array $attachments
    ): void {
        DB::table(
            (new DocumentationItem())->getTable()
        )->insert([
            'user_id' => $userId,

            'prilozi' => json_encode(
                $attachments
            ),

            'created_at' => now(),

            'updated_at' => now(),
        ]);
    }

    public function test_private_attachments_are_counted_for_correct_organization(): void
    {
        $this->putFile(
            'local',
            'chemicals/owner-a.pdf',
            1
        );

        $this->putFile(
            'local',
            'documentation/owner-a.pdf',
            2
        );

        $this->putFile(
            'local',
            'chemicals/owner-b.pdf',
            4
        );

        $this->chemical(
            10,
            [
                'chemicals/owner-a.pdf',
            ]
        );

        /*
         * Prilog podkorisnika pripada
         * kvoti njegove organizacije.
         */
        $this->documentation(
            11,
            [
                'documentation/owner-a.pdf',
            ]
        );

        $this->chemical(
            20,
            [
                'chemicals/owner-b.pdf',
            ]
        );

        $service = app(
            StorageQuotaService::class
        );

        $this->assertSame(
            3.0,
            $service->usedMbForOwner(10)
        );

        $this->assertSame(
            4.0,
            $service->usedMbForOwner(20)
        );
    }

    public function test_legacy_and_duplicate_attachments_are_counted_only_once(): void
    {
        /*
         * Ista putanja postoji na oba diska.
         * Privatni disk ima prednost.
         */
        $this->putFile(
            'local',
            'chemicals/shared.pdf',
            1
        );

        $this->putFile(
            'public',
            'chemicals/shared.pdf',
            5
        );

        /*
         * Stari prilog postoji samo
         * na javnom disku.
         */
        $this->putFile(
            'public',
            'documentation/legacy.pdf',
            2
        );

        $this->chemical(
            10,
            [
                'chemicals/shared.pdf',
                'chemicals/shared.pdf',
            ]
        );

        $this->chemical(
            10,
            [
                'chemicals/shared.pdf',
            ]
        );

        $this->documentation(
            10,
            [
                'documentation/legacy.pdf',
            ]
        );

        $this->documentation(
            10,
            [
                'documentation/legacy.pdf',
            ]
        );

        $service = app(
            StorageQuotaService::class
        );

        $this->assertSame(
            3.0,
            $service->usedMbForOwner(10)
        );
    }

    public function test_archived_attachments_remain_counted_but_missing_files_do_not(): void
    {
        $this->putFile(
            'local',
            'chemicals/archived.pdf',
            1
        );

        $this->chemical(
            10,
            [
                'chemicals/archived.pdf',
            ],
            true
        );

        $this->documentation(
            10,
            [
                'documentation/missing.pdf',
            ]
        );

        $service = app(
            StorageQuotaService::class
        );

        /*
         * Arhivirani zapis i dalje zauzima
         * prostor dok njegova datoteka postoji.
         */
        $this->assertSame(
            1.0,
            $service->usedMbForOwner(10)
        );

        Storage::disk('local')->delete(
            'chemicals/archived.pdf'
        );

        $this->assertSame(
            0.0,
            $service->usedMbForOwner(10)
        );
    }
}