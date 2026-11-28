<?php

namespace App\Http\Controllers;

use App\Filament\Resources\Inspections\InspectionResource;
use App\Filament\Resources\Observations\ObservationResource;
use App\Models\InspectionFinding;
use App\Support\InspectionFindingPhotoStorage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InspectionFindingPhotoPreviewController extends Controller
{
    public function __invoke(InspectionFinding $finding): BinaryFileResponse
    {
        abort_unless(auth()->check(), 403);

        // Read access for inspection viewers; preserve the existing
        // permission combination used during Finding -> Observation creation.
        abort_unless(
            InspectionResource::canViewModule()
            || (
                ObservationResource::canCreate()
                && InspectionResource::canUpdateModuleRecord()
            ),
            403
        );

        abort_unless(
            $finding->inspection !== null
            && InspectionResource::getEloquentQuery()
                ->whereKey($finding->inspection_id)
                ->exists(),
            404
        );

        $file = InspectionFindingPhotoStorage::fullPath($finding->photo_path);
        abort_if($file === null, 404);

        $mime = mime_content_type($file) ?: '';

        abort_unless(in_array($mime, [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
        ], true), 404);

        return response()->file($file, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
