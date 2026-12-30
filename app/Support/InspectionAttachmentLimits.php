<?php

namespace App\Support;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class InspectionAttachmentLimits
{
    public const MAX_FILES = 10;

    public const MAX_FILE_KB = 51200;

    public const MAX_TOTAL_BYTES =
        self::MAX_FILE_KB * 1024;

    /*
     * Validacija ukupnog broja i veličine priloga.
     *
     * Uređivanje postojećeg zapisa:
     * računaju se postojeći zadržani prilozi
     * i novododane datoteke.
     *
     * Novo ispitivanje:
     * računaju se samo novi prilozi.
     */

    public static function rule(
        array $existingPaths = []
    ): Closure {
        return static function (
            string $attribute,
            mixed $value,
            Closure $fail
        ) use ($existingPaths): void {

            /*
             * Prilozi nisu obavezni.
             */

            if ($value === null || $value === []) {
                return;
            }

            if (! is_array($value)) {
                $fail('Neispravan popis priloga.');

                return;
            }

            if (count($value) > self::MAX_FILES) {
                $fail(
                    'Dopušteno je najviše 10 priloga.'
                );

                return;
            }

            $totalBytes = 0;

            foreach ($value as $file) {
                try {

                    /*
                     * Novo učitana datoteka.
                     */

                    if ($file instanceof UploadedFile) {
                        $bytes = $file->getSize();
                    }

                    /*
                     * Postojeća datoteka.
                     *
                     * Smijemo provjeravati samo putanje
                     * koje pripadaju postojećem zapisu.
                     */

                    elseif (
                        is_string($file)
                        && in_array(
                            $file,
                            $existingPaths,
                            true
                        )
                    ) {
                        $path = str_replace(
                            '\\',
                            '/',
                            $file
                        );

                        $path = ltrim($path, '/');

                        if (
                            $path === ''
                            || str_contains($path, "\0")
                            || preg_match(
                                '#(^|/)\.\.?(/|$)#',
                                $path
                            ) === 1
                        ) {
                            $fail(
                                'Neispravna putanja priloga.'
                            );

                            return;
                        }

                        $disk = Storage::disk('public');

                        if (! $disk->exists($path)) {
                            $fail(
                                'Postojeći prilog nije pronađen.'
                            );

                            return;
                        }

                        $bytes = $disk->size($path);
                    } else {
                        $fail(
                            'Neispravan ili nedopušten prilog.'
                        );

                        return;
                    }

                    if (
                        ! is_int($bytes)
                        || $bytes < 0
                    ) {
                        $fail(
                            'Nije moguće očitati veličinu priloga.'
                        );

                        return;
                    }

                    $totalBytes += $bytes;

                    if (
                        $totalBytes
                            > self::MAX_TOTAL_BYTES
                    ) {
                        $fail(
                            'Ukupna veličina svih priloga '
                            . 'ne smije biti veća od 50 MB.'
                        );

                        return;
                    }

                } catch (Throwable $exception) {
                    report($exception);

                    $fail(
                        'Nije moguće provjeriti veličinu priloga.'
                    );

                    return;
                }
            }
        };
    }
}