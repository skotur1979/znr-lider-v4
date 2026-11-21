<?php

use App\Models\LearningMaterial;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        $path = 'learning-materials/Radna oprema - Upute za korištenje modula.docx';

        $disk = Storage::disk('local');

        $invalidFile = ! $disk->exists($path)
            || $disk->size($path) === 0;

        if (! $invalidFile) {
            return;
        }

        LearningMaterial::query()
            ->where('is_active', true)
            ->get()
            ->filter(
                fn (LearningMaterial $material): bool =>
                    in_array(
                        $path,
                        $material->getAllFiles(),
                        true
                    )
            )
            ->each(
                fn (LearningMaterial $material) =>
                    $material->updateQuietly([
                        'is_active' => false,
                    ])
            );
    }

    public function down(): void
    {
        /*
         * Namjerno ne reaktiviramo materijale.
         *
         * Ne možemo pouzdano znati jesu li prije ove
         * migracije bili aktivni ili ručno deaktivirani.
         */
    }
};