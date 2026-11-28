<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Inspection findings: new photos are stored on local/private.
 * Existing public files are READ ONLY and never moved or deleted.
 */
final class InspectionFindingPhotoStorage
{
    public static function relativePath(?string $stored): ?string
    {
        if (
            blank($stored)
            || str_contains($stored, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $stored) === 1
        ) {
            return null;
        }

        $path = trim($stored);

        if (str_starts_with($path, '/storage/')) {
            $path = substr($path, strlen('/storage/'));
        } elseif (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        if (! str_starts_with($path, 'inspection-findings/')) {
            return null;
        }

        $basename = substr($path, strlen('inspection-findings/'));

        if (
            $basename === ''
            || $basename === '.'
            || $basename === '..'
            || str_contains($basename, '/')
            || str_contains($basename, '\\')
            || str_contains($basename, '..')
        ) {
            return null;
        }

        return $path;
    }

    /**
     * Resolve safely to a physical image: private first, legacy public second.
     * No writes, copies or deletes. No path outside inspection-findings/.
     */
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

            $root = realpath($disk->path('inspection-findings'));
            $file = realpath($disk->path($path));

            if (
                $root === false
                || $file === false
                || ! is_file($file)
                || ! is_readable($file)
            ) {
                continue;
            }

            $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';
            $normalizedFile = str_replace('\\', '/', $file);

            if (! str_starts_with($normalizedFile, $normalizedRoot)) {
                continue;
            }

            return $file;
        }

        return null;
    }
}
