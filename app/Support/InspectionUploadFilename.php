<?php

namespace App\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InspectionUploadFilename
{
    private const ALLOWED_EXTENSIONS = [
        'pdf',
        'doc',
        'docx',
        'xls',
        'xlsx',
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp',
        'zip',
        'rar',
    ];

    /*
     * Generiranje jedinstvene relativne putanje
     * za priloge radne opreme i ostalih ispitivanja.
     *
     * Zadržavamo prepoznatljiv naziv datoteke,
     * ali svaki prilog dobiva vlastiti UUID direktorij.
     */
    public static function make(
        string $originalName
    ): string {
        $originalName = basename(
            str_replace('\\', '/', $originalName)
        );

        $extension = strtolower(
            pathinfo(
                $originalName,
                PATHINFO_EXTENSION
            )
        );

        /*
         * Dopuštamo samo poznate ekstenzije.
         */
        if (! in_array(
            $extension,
            self::ALLOWED_EXTENSIONS,
            true
        )) {
            throw ValidationException::withMessages([
                'pdf' =>
                    'Nedopuštena ekstenzija datoteke.',
            ]);
        }

        $name = pathinfo(
            $originalName,
            PATHINFO_FILENAME
        );

        /*
         * Normalizacija naziva.
         */
        $name = Str::ascii($name);

        $name = preg_replace(
            '/[^A-Za-z0-9._-]+/',
            '-',
            $name
        ) ?? '';

        $name = trim(
            $name,
            '.-_'
        );

        $name = substr(
            $name,
            0,
            120
        );

        if ($name === '') {
            $name = 'prilog';
        }

        /*
         * Zaštita od rezerviranih naziva
         * datoteka na Windows sustavu.
         */
        if (
            preg_match(
                '/\A(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|\z)/i',
                $name
            ) === 1
        ) {
            $name = 'prilog-' . $name;
        }

        /*
         * Relativna putanja unutar postojećeg
         * direktorija pdfs.
         */
        return
            'inspection-uploads/'
            . Str::uuid()
            . '/'
            . $name
            . '.'
            . $extension;
    }
}