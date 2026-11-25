<?php

namespace Tests\Feature;

use App\Support\ObservationPhotoStorage;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ObservationsPhotoStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! app()->environment('testing')) {
            throw new \RuntimeException('Photo storage tests may run only in the testing environment.');
        }

        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_private_photo_is_preferred_to_legacy_public_copy(): void
    {
        Storage::disk('local')->put('observations/picture.jpg', 'private photo');
        Storage::disk('public')->put('observations/picture.jpg', 'public photo');

        $resolved = ObservationPhotoStorage::fullPath('observations/picture.jpg');

        $this->assertNotNull($resolved);
        $this->assertSame('private photo', file_get_contents($resolved));
    }

    public function test_legacy_public_photo_remains_available(): void
    {
        Storage::disk('public')->put('observations/legacy.jpg', 'legacy photo');

        $resolved = ObservationPhotoStorage::fullPath('/storage/observations/legacy.jpg');

        $this->assertNotNull($resolved);
        $this->assertSame('legacy photo', file_get_contents($resolved));
    }

    public function test_storage_prefixed_legacy_photo_is_supported(): void
    {
        Storage::disk('public')->put('observations/legacy.jpg', 'legacy');

        $this->assertNotNull(
            ObservationPhotoStorage::fullPath('storage/observations/legacy.jpg')
        );
    }

    public function test_invalid_and_out_of_scope_paths_are_rejected(): void
    {
        Storage::disk('public')->put('observations/picture.jpg', 'photo');

        foreach ([
            null,
            '',
            'employees/private.jpg',
            '../observations/picture.jpg',
            'observations/../picture.jpg',
            'observations//picture.jpg',
            'observations/./picture.jpg',
            'observations\\picture.jpg',
            'observations/picture.jpg' . "\0",
        ] as $path) {
            $this->assertNull(ObservationPhotoStorage::fullPath($path));
        }
    }

    public function test_missing_photo_returns_null(): void
    {
        $this->assertNull(ObservationPhotoStorage::fullPath('observations/missing.jpg'));
    }
}
