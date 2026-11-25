<?php

namespace App\Http\Controllers;

use App\Models\Observation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Authorized photograph endpoint for Observations.
 *
 * Phase 1: private (local) disk first, then read-only public legacy fallback.
 * The public legacy copies MUST be removed after the migration: this endpoint
 * cannot protect a file that remains directly accessible via /storage/.
 */
class ObservationPhotoController extends Controller
{
    public function __invoke(Request $request, int $observation): StreamedResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        abort_unless(
            $user instanceof User && $user->canAccessApplication(),
            403
        );

        abort_unless(
            $user->hasModulePermission('observations', 'view'),
            403
        );

        // Soft-deleted Observations are intentionally excluded.
        $record = Observation::query()->findOrFail($observation);

        // Match BaseResource: business observations belong to ownerId(),
        // rather than an arbitrary user id submitted by a client.
        abort_if(
            ! $user->isSuperAdmin()
                && (int) $record->user_id !== (int) $user->ownerId(),
            404
        );

        $path = self::relativePhotoPath($record->picture_path);
        abort_if($path === null, 404);

        foreach (['local', 'public'] as $diskName) {
            $disk = Storage::disk($diskName);

            if (! $disk->exists($path)) {
                continue;
            }

            // Never serve a file reached by traversing a symlink outside of
            // the dedicated observations folder (both Windows and Linux).
            $root = realpath($disk->path('observations'));
            $actual = realpath($disk->path($path));

            abort_unless(
                $root !== false
                    && $actual !== false
                    && str_starts_with($actual, $root . DIRECTORY_SEPARATOR),
                404
            );

            // Disallow SVG / HTML and other potentially active content.
            abort_unless(
                in_array($disk->mimeType($path), [
                    'image/jpeg',
                    'image/png',
                    'image/webp',
                    'image/gif',
                    'image/avif',
                    'image/bmp',
                    'image/heic',
                ], true),
                404
            );

            return $disk->response(
                $path,
                null,
                [
                    'Cache-Control' => 'private, no-store, max-age=0',
                    'X-Content-Type-Options' => 'nosniff',
                ],
                'inline'
            );
        }

        abort(404);
    }

    private static function relativePhotoPath(?string $stored): ?string
    {
        if (blank($stored) || str_contains($stored, '\\')) {
            return null;
        }

        $path = trim($stored);

        if (str_starts_with($path, '/storage/')) {
            $path = substr($path, strlen('/storage/'));
        } elseif (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        if (! str_starts_with($path, 'observations/')) {
            return null;
        }

        $segments = explode('/', $path);

        foreach ($segments as $segment) {
            if (
                $segment === ''
                || $segment === '.'
                || $segment === '..'
                || preg_match('/[\x00-\x1F\x7F]/', $segment)
            ) {
                return null;
            }
        }

        return $path;
    }
}
