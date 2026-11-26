<?php

namespace Tests\Feature;

use App\Exports\ObservationsExport;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * Tests the actual image-path resolver used by the Observations XLSX export.
 * These tests do NOT generate XLSX or PDF files; verify that separately.
 */
class ObservationsExportPhotoPathTest extends TestCase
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
                'Photo export tests require testing + SQLite :memory:. No real storage or DB was modified.'
            );
        }

        Storage::fake('local');
        Storage::fake('public');
    }

    /**
     * Call the existing private helper without executing the export's constructor
     * or touching the database. Reflection is used only in this test.
     */
    private function resolveExcelPhotoPath(string $storedPath): ?string
    {
        $exportClass = new ReflectionClass(ObservationsExport::class);
        $export = $exportClass->newInstanceWithoutConstructor();

        /** @var ?string $resolved */
        $resolved = $exportClass
            ->getMethod('pictureFullPath')
            ->invoke($export, $storedPath);

        return $resolved;
    }

    public function test_excel_helper_prefers_private_photo_over_public_copy(): void
    {
        Storage::disk('local')->put('observations/export-check.jpg', 'PRIVATE');
        Storage::disk('public')->put('observations/export-check.jpg', 'PUBLIC');

        $resolved = $this->resolveExcelPhotoPath('observations/export-check.jpg');

        $this->assertNotNull($resolved);
        $this->assertSame('PRIVATE', file_get_contents($resolved));
    }

    public function test_excel_helper_supports_legacy_public_photo_path(): void
    {
        Storage::disk('public')->put('observations/legacy-export.jpg', 'LEGACY');

        foreach ([
            'observations/legacy-export.jpg',
            'storage/observations/legacy-export.jpg',
            '/storage/observations/legacy-export.jpg',
        ] as $storedPath) {
            $resolved = $this->resolveExcelPhotoPath($storedPath);

            $this->assertNotNull($resolved);
            $this->assertSame('LEGACY', file_get_contents($resolved));
        }
    }

    public function test_excel_helper_rejects_unsafe_and_out_of_scope_paths(): void
    {
        Storage::disk('public')->put('observations/export-check.jpg', 'PUBLIC');

        foreach ([
            '../observations/export-check.jpg',
            'employees/export-check.jpg',
            'observations/../export-check.jpg',
            'observations/./export-check.jpg',
            'observations\\export-check.jpg',
            "observations/export-check.jpg\0",
        ] as $storedPath) {
            $this->assertNull($this->resolveExcelPhotoPath($storedPath));
        }
    }

    public function test_excel_helper_returns_null_for_missing_photo(): void
    {
        $this->assertNull(
            $this->resolveExcelPhotoPath('observations/missing-export.jpg')
        );
    }
}
