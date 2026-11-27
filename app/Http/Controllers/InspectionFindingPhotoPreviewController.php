<?php

namespace App\Http\Controllers;

use App\Filament\Resources\Inspections\InspectionResource;
use App\Filament\Resources\Observations\ObservationResource;
use App\Models\InspectionFinding;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InspectionFindingPhotoPreviewController extends Controller
{
    public function __invoke(InspectionFinding $finding): BinaryFileResponse
    {
        abort_unless(auth()->check(), 403);

        // Korisnik mora imati potrebne ovlasti.
        abort_unless(
            ObservationResource::canCreate()
            && InspectionResource::canUpdateModuleRecord(),
            403
        );

        // Provjera pripadnosti nalaza organizaciji.
        abort_unless(
            $finding->inspection !== null
            && InspectionResource::getEloquentQuery()
                ->whereKey($finding->inspection_id)
                ->exists(),
            404
        );

        $path = trim((string) $finding->photo_path);

        $prefix = 'inspection-findings/';

        $basename = str_starts_with($path, $prefix)
            ? substr($path, strlen($prefix))
            : '';

        // Dozvoljene su samo fotografije iz direktorija nalaza.
        abort_unless(
            $basename !== ''
            && $basename !== '.'
            && $basename !== '..'
            && ! str_contains($basename, '/')
            && ! str_contains($basename, '\\')
            && ! str_contains($basename, '..')
            && ! str_contains($basename, "\0"),
            404
        );

        $disk = Storage::disk('public');

        $root = realpath(
            $disk->path('inspection-findings')
        );

        $file = realpath(
            $disk->path($path)
        );

        abort_unless(
            $root !== false
            && $file !== false
            && is_file($file),
            404
        );

        $normalizedRoot =
            rtrim(str_replace('\\', '/', $root), '/') . '/';

        $normalizedFile =
            str_replace('\\', '/', $file);

        abort_unless(
            str_starts_with($normalizedFile, $normalizedRoot),
            404
        );

        $mime = mime_content_type($file) ?: '';

        abort_unless(
            in_array($mime, [
                'image/jpeg',
                'image/png',
                'image/gif',
                'image/webp',
            ], true),
            404
        );

        return response()->file($file, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
