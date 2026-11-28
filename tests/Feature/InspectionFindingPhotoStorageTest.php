<?php

namespace Tests\Feature;

use App\Support\InspectionFindingPhotoStorage;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InspectionFindingPhotoStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_private_has_priority_but_public_legacy_is_not_removed(): void
    {
        $path = 'inspection-findings/old.jpg';
        Storage::disk('public')->put($path, 'public bytes');

        $this->assertSame(
            realpath(Storage::disk('public')->path($path)),
            InspectionFindingPhotoStorage::fullPath($path)
        );

        Storage::disk('local')->put($path, 'private bytes');

        $this->assertSame(
            realpath(Storage::disk('local')->path($path)),
            InspectionFindingPhotoStorage::fullPath($path)
        );

        Storage::disk('public')->assertExists($path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_legacy_storage_prefix_is_supported(): void
    {
        Storage::disk('public')->put('inspection-findings/legacy.png', 'bytes');

        $this->assertSame(
            'inspection-findings/legacy.png',
            InspectionFindingPhotoStorage::relativePath('/storage/inspection-findings/legacy.png')
        );
        $this->assertNotNull(
            InspectionFindingPhotoStorage::fullPath('storage/inspection-findings/legacy.png')
        );
    }

    public function test_unsafe_or_unrelated_paths_are_rejected(): void
    {
        foreach ([
            '../inspection-findings/photo.png',
            'inspection-findings/../photo.png',
            'inspection-findings/subdir/photo.png',
            'inspection-findings/..\\photo.png',
            'observations/photo.png',
            'inspection-findings/',
            'inspection-findings/photo.png' . "\n",
        ] as $path) {
            $this->assertNull(InspectionFindingPhotoStorage::relativePath($path));
            $this->assertNull(InspectionFindingPhotoStorage::fullPath($path));
        }
    }
}
