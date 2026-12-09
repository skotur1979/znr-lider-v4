<?php

namespace App\Services;

use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\User;
use App\Models\WorkLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class WorkLocationAttachmentService
{
    public const MAX_FILES = 5;

    public const MAX_FILE_SIZE = 30720;

    public const ALLOWED_EXTENSIONS = [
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
    ];

    public const ALLOWED_MIME_TYPES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ];

    /*
    |--------------------------------------------------------------------------
    | Dodavanje privatnih priloga
    |--------------------------------------------------------------------------
    */

    public function add(
        WorkLocation $record,
        array $files
    ): void {
        abort_unless(
            WorkLocationResource::canEdit($record),
            403
        );

        $files = array_values($files);

        if (
            count($files) === 0
            || count($files) > self::MAX_FILES
        ) {
            throw ValidationException::withMessages([
                'attachments' =>
                    'Odaberite od jedne do pet datoteka.',
            ]);
        }

        /*
         * Prihvaćamo isključivo stvarno učitane
         * privremene datoteke.
         *
         * Ne prihvaćamo putanje postojećih datoteka
         * koje je dostavio korisnik.
         */

        foreach ($files as $file) {

            if (! $file instanceof TemporaryUploadedFile) {
                throw ValidationException::withMessages([
                    'attachments' =>
                        'Dostavljena datoteka nije ispravna.',
                ]);
            }

            $extension = strtolower(
                $file->getClientOriginalExtension()
            );

            if (
                ! in_array(
                    $extension,
                    self::ALLOWED_EXTENSIONS,
                    true
                )
            ) {
                throw ValidationException::withMessages([
                    'attachments' =>
                        'Odabrana vrsta datoteke nije dopuštena.',
                ]);
            }

            Validator::make(
                ['attachments' => $file],
                [
                    'attachments' => [
                        'required',
                        'file',
                        'max:' . self::MAX_FILE_SIZE,
                        'mimes:' . $extension,
                    ],
                ]
            )->validate();
        }

        $storedPaths = [];

        try {

            DB::transaction(
                function () use (
                    $record,
                    $files,
                    &$storedPaths
                ): void {

                    /*
                     * Zaključavanje vlasnika i lokacije
                     * tijekom spremanja novih priloga.
                     */

                    User::query()
                        ->whereKey($record->user_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $location = WorkLocation::query()
                        ->whereKey($record->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    abort_unless(
                        WorkLocationResource::canEdit(
                            $location
                        ),
                        403
                    );

                    $existing =
                        $location->attachments ?? [];

                    /*
                     * Najviše pet priloga ukupno.
                     */

                    if (
                        count($existing) + count($files)
                        > self::MAX_FILES
                    ) {
                        throw ValidationException::withMessages([
                            'attachments' =>
                                'Lokacija može imati najviše pet priloga.',
                        ]);
                    }

                    /*
                     * Postojeća kvota organizacije.
                     */

                    if (
                        ! app(StorageQuotaService::class)
                            ->canUpload(
                                $files,
                                (int) $location->user_id
                            )
                    ) {
                        throw ValidationException::withMessages([
                            'attachments' =>
                                'Dosegnut je maksimalni prostor za pohranu organizacije.',
                        ]);
                    }

                    /*
                     * Privatno spremanje datoteka.
                     */

                    $directory =
                        $location->attachmentDirectory();

                    $disk = Storage::disk('local');

                    foreach ($files as $file) {

                        $fileName =
                            $this->safeFileName($file);

                        $expectedPath =
                            $directory . '/' . $fileName;

                        if (
                            ! $location->isSafeAttachmentPath(
                                $expectedPath
                            )
                        ) {
                            throw new \RuntimeException(
                                'Neispravna putanja priloga lokacije.'
                            );
                        }

                        $storedPaths[] = $expectedPath;

                        $path = $file->storeAs(
                            $directory,
                            $fileName,
                            [
                                'disk' => 'local',
                                'visibility' => 'private',
                            ]
                        );

                        if (
                            $path !== $expectedPath
                            || ! $disk->exists($expectedPath)
                            || $disk->size($expectedPath)
                                !== $file->getSize()
                        ) {
                            throw new \RuntimeException(
                                'Spremanje priloga nije uspjelo.'
                            );
                        }
                    }

                    /*
                     * Spremanje putanja u postojeće
                     * JSON polje attachments.
                     */

                    $location->attachments = array_values(
                        array_merge(
                            $existing,
                            $storedPaths
                        )
                    );

                    if (! $location->save()) {
                        throw new \RuntimeException(
                            'Spremanje evidencije priloga nije uspjelo.'
                        );
                    }
                }
            );

        } catch (\Throwable $exception) {

            /*
             * Ako spremanje zapisa nije uspjelo,
             * uklanjamo samo novoučitane datoteke.
             *
             * Postojeći prilozi ostaju netaknuti.
             */

            foreach ($storedPaths as $path) {
                try {
                    Storage::disk('local')->delete(
                        $path
                    );
                } catch (\Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            throw $exception;
        }
    }
    /*
    |--------------------------------------------------------------------------
    | Uklanjanje pojedinačnog priloga
    |--------------------------------------------------------------------------
    */

    public function remove(
        WorkLocation $record,
        string $path
    ): void {
        abort_unless(
            WorkLocationResource::canEdit($record),
            403
        );

        DB::transaction(
            function () use (
                $record,
                $path
            ): void {

                User::query()
                    ->whereKey($record->user_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $location = WorkLocation::query()
                    ->whereKey($record->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    WorkLocationResource::canEdit(
                        $location
                    ),
                    403
                );

                /*
                 * Dopušteno je ukloniti samo prilog
                 * evidentiran na konkretnoj lokaciji.
                 */

                abort_unless(
                    $location->hasAttachment($path),
                    403
                );

                $location->attachments = array_values(
                    array_filter(
                        $location->attachments ?? [],
                        static fn ($file): bool =>
                            $file !== $path
                    )
                );

                if (! $location->save()) {
                    throw new \RuntimeException(
                        'Uklanjanje evidencije priloga nije uspjelo.'
                    );
                }

                /*
                 * Fizičku datoteku uklanjamo tek nakon
                 * uspješnog spremanja promjene u bazu.
                 */

                DB::afterCommit(
                    static function () use ($path): void {

                        try {

                            $disk = Storage::disk('local');

                            if (
                                $disk->exists($path)
                                && ! $disk->delete($path)
                            ) {
                                throw new \RuntimeException(
                                    'Fizičko uklanjanje priloga nije uspjelo: '
                                    . $path
                                );
                            }

                        } catch (\Throwable $exception) {

                            report($exception);
                        }
                    }
                );
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Siguran naziv datoteke
    |--------------------------------------------------------------------------
    */

    protected function safeFileName(
        TemporaryUploadedFile $file
    ): string {
        $extension = strtolower(
            $file->getClientOriginalExtension()
        );

        $originalName = pathinfo(
            $file->getClientOriginalName(),
            PATHINFO_FILENAME
        );

        $name = Str::ascii($originalName);

        $name = preg_replace(
            '/[^A-Za-z0-9_-]+/',
            '_',
            $name
        ) ?? '';

        $name = trim($name, '_-');

        $name = substr($name, 0, 100);

        if ($name === '') {
            $name = 'prilog';
        }

        return (string) Str::ulid()
            . '_'
            . $name
            . '.'
            . $extension;
    }
}
