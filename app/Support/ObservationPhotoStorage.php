<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Resolve an observation photograph from the private disk first, with a
 * read-only fallback for legacy images that have not yet been migrated.
 *
 * The returned path is always canonical and inside observations/ on one
 * of the two explicitly supported local disks.
 */
final class ObservationPhotoStorage
{
    public static function relativePath(?string $stored): ?string
    {
        if (
        blank($stored)
        || str_contains($stored, '\\')
        || preg_match('/[\\x00-\\x1F\\x7F]/', $stored) === 1
    ) {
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

        foreach (explode('/', $path) as $segment) {
            if (
                $segment === ''
                || $segment === '.'
                || $segment === '..'
                || preg_match('/[\x00-\x1F\x7F]/', $segment) === 1
            ) {
                return null;
            }
        }

        return $path;
    }

    public static function fullPath(?string $stored): ?string
    {
        $path = self::relativePath($stored);

        if ($path === null) {
            return null;
        }

        foreach (['local', 'public'] as $diskName) {
            $disk = Storage::disk($diskName);

            if (! $disk->exists($path)) {
                continue;
            }

            $root = realpath($disk->path('observations'));
            $resolved = realpath($disk->path($path));

            if (
                $root === false
                || $resolved === false
                || ! str_starts_with($resolved, $root . DIRECTORY_SEPARATOR)
                || ! is_file($resolved)
                || ! is_readable($resolved)
            ) {
                continue;
            }

            return $resolved;
        }

        return null;
    }
}
