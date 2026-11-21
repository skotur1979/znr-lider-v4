<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');

        /*
         * Premještamo sve postojeće Learning Center datoteke,
         * uključujući eventualne legacy/orphan datoteke.
         */
        $files = collect(
            $public->allFiles('learning-materials')
        )
            ->map(
                fn (string $path): string =>
                    str_replace(
                        '\\',
                        '/',
                        ltrim(trim($path), '/')
                    )
            )
            ->filter()
            ->unique()
            ->values();

        if ($files->isEmpty()) {
            return;
        }

        $private->makeDirectory(
            'learning-materials'
        );

        /*
         * FAZA 1:
         * Kopiranje i provjera svih datoteka.
         *
         * Ništa se ne briše iz public storagea
         * dok sve private kopije nisu potvrđene.
         */
        foreach ($files as $path) {
            if (! $public->exists($path)) {
                throw new \RuntimeException(
                    "Learning material file missing from public storage: {$path}"
                );
            }

            if (! $private->exists($path)) {
                $stream = $public->readStream(
                    $path
                );

                if ($stream === false) {
                    throw new \RuntimeException(
                        "Unable to read learning material file: {$path}"
                    );
                }

                try {
                    $written = $private->writeStream(
                        $path,
                        $stream
                    );
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                if ($written === false) {
                    throw new \RuntimeException(
                        "Unable to copy learning material file to private storage: {$path}"
                    );
                }
            }

            if (! $private->exists($path)) {
                throw new \RuntimeException(
                    "Learning material private copy does not exist: {$path}"
                );
            }

            $publicSize = $public->size(
                $path
            );

            $privateSize = $private->size(
                $path
            );

            if ($publicSize !== $privateSize) {
                throw new \RuntimeException(
                    "Learning material size verification failed: {$path}"
                );
            }

            $publicHash = hash_file(
                'sha256',
                $public->path($path)
            );

            $privateHash = hash_file(
                'sha256',
                $private->path($path)
            );

            if (
                $publicHash === false
                || $privateHash === false
                || ! hash_equals(
                    $publicHash,
                    $privateHash
                )
            ) {
                throw new \RuntimeException(
                    "Learning material hash verification failed: {$path}"
                );
            }
        }

        /*
         * FAZA 2:
         * Sve kopije su potvrđene.
         *
         * Tek sada uklanjamo javne originale.
         */
        foreach ($files as $path) {
            $deleted = $public->delete(
                $path
            );

            if (! $deleted) {
                throw new \RuntimeException(
                    "Unable to remove public learning material file: {$path}"
                );
            }

            if ($public->exists($path)) {
                throw new \RuntimeException(
                    "Public learning material file still exists after deletion: {$path}"
                );
            }
        }

        /*
         * Nakon uspješnog premještanja više ne želimo
         * javni learning-materials direktorij.
         */
        if (
            empty(
                $public->allFiles(
                    'learning-materials'
                )
            )
        ) {
            $public->deleteDirectory(
                'learning-materials'
            );
        }
    }

    public function down(): void
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');

        $files = collect(
            $private->allFiles('learning-materials')
        )
            ->map(
                fn (string $path): string =>
                    str_replace(
                        '\\',
                        '/',
                        ltrim(trim($path), '/')
                    )
            )
            ->filter()
            ->unique()
            ->values();

        if ($files->isEmpty()) {
            return;
        }

        $public->makeDirectory(
            'learning-materials'
        );

        /*
         * Rollback vraća public kopije kako bi starija
         * verzija aplikacije ponovno mogla koristiti
         * public disk.
         *
         * Private kopije se namjerno ne brišu.
         */
        foreach ($files as $path) {
            if (! $private->exists($path)) {
                continue;
            }

            if (! $public->exists($path)) {
                $stream = $private->readStream(
                    $path
                );

                if ($stream === false) {
                    throw new \RuntimeException(
                        "Unable to read private learning material file during rollback: {$path}"
                    );
                }

                try {
                    $written = $public->writeStream(
                        $path,
                        $stream
                    );
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                if ($written === false) {
                    throw new \RuntimeException(
                        "Unable to restore public learning material file: {$path}"
                    );
                }
            }

            if (! $public->exists($path)) {
                throw new \RuntimeException(
                    "Learning material rollback file is missing: {$path}"
                );
            }

            if (
                $public->size($path)
                !== $private->size($path)
            ) {
                throw new \RuntimeException(
                    "Learning material rollback size verification failed: {$path}"
                );
            }

            $publicHash = hash_file(
                'sha256',
                $public->path($path)
            );

            $privateHash = hash_file(
                'sha256',
                $private->path($path)
            );

            if (
                $publicHash === false
                || $privateHash === false
                || ! hash_equals(
                    $publicHash,
                    $privateHash
                )
            ) {
                throw new \RuntimeException(
                    "Learning material rollback hash verification failed: {$path}"
                );
            }
        }
    }
};