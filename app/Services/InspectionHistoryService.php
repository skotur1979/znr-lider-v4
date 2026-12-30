<?php

namespace App\Services;

use App\Filament\Resources\Machines\MachineResource;
use App\Filament\Resources\Miscellaneouses\MiscellaneousResource;
use App\Models\InspectionHistory;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\User;
use App\Support\InspectionAttachmentLimits;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class InspectionHistoryService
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
     * Verzija zapisa služi za provjeru je li zapis
     * izmijenjen nakon otvaranja obrasca.
     */
    public function versionFor(
        Machine|Miscellaneous $record
    ): string {
        $examinerField = $record instanceof Machine
            ? 'examined_by'
            : 'examiner';

        return hash(
            'sha256',
            serialize([
                $record::class,
                $record->getKey(),
                $record->getRawOriginal('user_id'),
                $record->getRawOriginal(
                    'examination_valid_from'
                ),
                $record->getRawOriginal(
                    'examination_valid_until'
                ),
                $record->getRawOriginal($examinerField),
                $record->getRawOriginal('report_number'),
                $record->getRawOriginal('remark'),
                $record->getRawOriginal('pdf'),
                $record->getRawOriginal('updated_at'),
            ])
        );
    }

    /*
     * Arhivira prethodno ispitivanje i sprema
     * novo ispitivanje na postojeći zapis.
     */
    public function renew(
        Machine|Miscellaneous $record,
        array $data,
        string $expectedVersion
    ): InspectionHistory {
        $user = Auth::user();

        abort_unless(
            $user instanceof User,
            403
        );

        $isMachine = $record instanceof Machine;

        $resource = $isMachine
            ? MachineResource::class
            : MiscellaneousResource::class;

        $module = $isMachine
            ? 'machines'
            : 'miscellaneous';

        /*
         * Zadržavamo postojeću logiku prava modula.
         */
        abort_unless(
            $resource::allowsModulePermission('view')
            && $resource::allowsModulePermission('update'),
            403
        );

        /*
         * Prilozi nisu obavezni.
         *
         * Ako polje pdf nije dostavljeno ili je null,
         * novo ispitivanje spremamo bez priloga.
         */
        $data['pdf'] = $data['pdf'] ?? [];

        $validated = $this->validateData(
            $data,
            $isMachine
        );

        $uploadedFiles = array_values(
            $validated['pdf'] ?? []
        );

        /*
         * Evidencija isključivo novih datoteka
         * nastalih ovom operacijom.
         */
        $writtenFiles = [];

        try {
            return DB::transaction(
                function () use (
                    $record,
                    $user,
                    $isMachine,
                    $module,
                    $validated,
                    $uploadedFiles,
                    $expectedVersion,
                    &$writtenFiles
                ): InspectionHistory {
                    /*
                     * Ne koristimo zastarjele podatke
                     * iz otvorenog Filament obrasca.
                     *
                     * Prvo zaključavamo vlasnika organizacije.
                     * Koristimo isti redoslijed zaključavanja
                     * kao kod lokacija i radilišta.
                     */
                    $ownerId = (int) $record->getRawOriginal(
                        'user_id'
                    );

                    abort_unless(
                        $ownerId > 0,
                        403
                    );

                    if (! $user->isSuperAdmin()) {
                        abort_unless(
                            $ownerId
                                === (int) $user->ownerId(),
                            403
                        );
                    }

                    $owner = DB::table('users')
                        ->where(
                            'id',
                            $ownerId
                        )
                        ->lockForUpdate()
                        ->first(['id']);

                    abort_unless(
                        $owner !== null,
                        403
                    );

                    /*
                     * Nakon vlasnika ponovno dohvaćamo
                     * matični zapis iz baze i zaključavamo
                     * ga do kraja transakcije.
                     *
                     * Soft-deleted zapisi nisu dopušteni.
                     */
                    $current = $record->newQuery()
                        ->whereKey($record->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    /*
                     * Ponovno provjeravamo ownership nakon
                     * zaključavanja stvarnog zapisa iz baze.
                     */
                    abort_unless(
                        (int) $current->user_id === $ownerId,
                        403
                    );

                    /*
                     * Sprječavamo spremanje preko zapisa
                     * koji je u međuvremenu izmijenjen.
                     */
                    if (! hash_equals(
                        $this->versionFor($current),
                        $expectedVersion
                    )) {
                        throw ValidationException::withMessages([
                            'examination_valid_from' =>
                                'Zapis je u međuvremenu izmijenjen. '
                                . 'Ponovno otvorite novo ispitivanje.',
                        ]);
                    }

                    /*
                     * Provjera prostora organizacije.
                     *
                     * Ako nema novih priloga, provjera
                     * storage kvote nije potrebna.
                     */
                    $this->ensureStorageQuota(
                        $ownerId,
                        $uploadedFiles
                    );

                    $examinerField = $isMachine
                        ? 'examined_by'
                        : 'examiner';

                    /*
                     * Podaci prethodnog ispitivanja.
                     */
                    $previousData = [
                        'examination_valid_from' =>
                            $current->examination_valid_from,
                        'examination_valid_until' =>
                            $current->examination_valid_until,
                        'examiner' =>
                            $current->{$examinerField},
                        'report_number' =>
                            $current->report_number,
                        'remark' =>
                            $current->remark,
                        'archived_by' =>
                            $user->getKey(),
                    ];

                    $batchId = (string) Str::uuid();

                    /*
                     * Privatna kopija prethodnih priloga.
                     *
                     * Ako prethodno ispitivanje nema
                     * priloga, povijest spremamo bez njih.
                     */
                    $previousData['pdf'] =
                        $this->archivePreviousFiles(
                            $current->pdf ?? [],
                            $ownerId,
                            $module,
                            (int) $current->getKey(),
                            $batchId,
                            $writtenFiles
                        );

                    /*
                     * Novi prilozi dobivaju vlastite
                     * jedinstvene putanje.
                     *
                     * Ako nisu dodani novi prilozi,
                     * rezultat će biti prazan niz.
                     */
                    $newFiles = $this->storeNewFiles(
                        $uploadedFiles,
                        $ownerId,
                        $module,
                        (int) $current->getKey(),
                        $batchId,
                        $writtenFiles
                    );

                    /*
                     * Mijenjamo isključivo podatke
                     * vezane uz ispitivanje.
                     */
                    $current->fill([
                        'examination_valid_from' =>
                            $validated['examination_valid_from'],

                        'examination_valid_until' =>
                            $validated['examination_valid_until'],

                        $examinerField =>
                            $validated['examiner'] ?? null,

                        'report_number' =>
                            $validated['report_number'] ?? null,

                        'remark' =>
                            $validated['remark'] ?? null,

                        'pdf' => $newFiles,
                    ]);

                    /*
                     * Ne stvaramo povijest ako
                     * nema nikakve stvarne promjene.
                     */
                    if (! $current->isDirty()) {
                        throw ValidationException::withMessages([
                            'examination_valid_from' =>
                                'Podaci novog ispitivanja '
                                . 'nisu promijenjeni.',
                        ]);
                    }

                    $history = $current
                        ->inspectionHistories()
                        ->create($previousData);

                    if (! $history->exists) {
                        throw new RuntimeException(
                            'Nije moguće spremiti povijest ispitivanja.'
                        );
                    }

                    if (! $current->save()) {
                        throw new RuntimeException(
                            'Nije moguće spremiti novo ispitivanje.'
                        );
                    }

                    return $history;
                }
            );
        } catch (Throwable $exception) {
            /*
             * Baza poništava transakciju, ali filesystem
             * nije dio SQL transakcije.
             *
             * Zato uklanjamo samo datoteke nastale
             * tijekom ove neuspjele operacije.
             */
            $this->cleanupWrittenFiles(
                $writtenFiles
            );

            throw $exception;
        }
    }

    /*
     * Validacija podataka novog ispitivanja.
     */
    /*
    * Validacija podataka novog ispitivanja.
    */
    private function validateData(
        array $data,
        bool $isMachine
    ): array {
        return Validator::make(
            $data,
            [
                'examination_valid_from' => [
                    'required',
                    'date_format:Y-m-d',
                ],
                'examination_valid_until' => [
                    'required',
                    'date_format:Y-m-d',
                    'after_or_equal:examination_valid_from',
                ],

                'examiner' => [
                    'nullable',
                    'string',
                    $isMachine ? 'max:191' : 'max:256',
                ],

                'report_number' => [
                    'nullable',
                    'string',
                    'max:191',
                ],

                'remark' => [
                    'nullable',
                    'string',
                    'max:1024',
                ],

                /*
                * Prilozi nisu obavezni.
                *
                * Najviše 10 priloga ukupne
                * veličine do 50 MB.
                */

                'pdf' => [
                    'sometimes',
                    'nullable',
                    'array',

                    'max:'
                        . InspectionAttachmentLimits::MAX_FILES,

                    InspectionAttachmentLimits::rule(),
                ],

                /*
                * Validacija pojedinačnih priloga.
                */

                'pdf.*' => [
                    'required',
                    'file',

                    'max:'
                        . InspectionAttachmentLimits::MAX_FILE_KB,

                    'mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png,gif,webp,zip,rar',
                ],
            ],
            [
                'examination_valid_until.after_or_equal' =>
                    'Datum do kada ispitivanje vrijedi '
                    . 'ne može biti prije početnog datuma.',

                'pdf.max' =>
                    'Dopušteno je najviše 10 priloga.',

                'pdf.*.max' =>
                    'Pojedinačni prilog ne smije biti veći od 50 MB.',

                'pdf.*.mimes' =>
                    'Format priložene datoteke nije dopušten.',
            ]
        )->validate();
    }

    /*
     * Provjera storage kvote za nove priloge.
     */
    private function ensureStorageQuota(
        int $ownerId,
        array $files
    ): void {
        /*
         * Spremanje bez priloga uvijek je dopušteno
         * što se tiče storage kvote.
         */
        if ($files === []) {
            return;
        }

        $quotaService = app(
            StorageQuotaService::class
        );

        $quotaMb = $quotaService
            ->quotaMbForOwner($ownerId);

        if ($quotaMb <= 0) {
            return;
        }

        $incomingBytes = 0;

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                throw ValidationException::withMessages([
                    'pdf' => 'Neispravan prilog.',
                ]);
            }

            $incomingBytes += (int) $file->getSize();
        }

        $incomingMb =
            $incomingBytes / 1024 / 1024;

        $usedMb = $quotaService
            ->usedMbForOwner($ownerId);

        if (($usedMb + $incomingMb) > $quotaMb) {
            throw ValidationException::withMessages([
                'pdf' =>
                    'Dosegnut je maksimalni prostor '
                    . 'za pohranu dokumenata organizacije.',
            ]);
        }
    }

    /*
     * Arhiviranje starih priloga.
     *
     * Izvorne datoteke ne brišemo i ne premještamo.
     */
    private function archivePreviousFiles(
        array $files,
        int $ownerId,
        string $module,
        int $recordId,
        string $batchId,
        array &$writtenFiles
    ): array {
        /*
         * Prethodno ispitivanje ne mora imati priloge.
         *
         * U tom slučaju ne pristupamo filesystemu
         * i povijest spremamo s praznim nizom priloga.
         */
        if ($files === []) {
            return [];
        }

        $archivedFiles = [];

        $processedPaths = [];

        $publicDisk = Storage::disk('public');

        $privateDisk = Storage::disk('local');

        foreach ($files as $file) {
            if (! is_string($file)) {
                throw new RuntimeException(
                    'Neispravan prethodni prilog.'
                );
            }

            if (trim($file) === '') {
                continue;
            }

            $source = ltrim(
                str_replace('\\', '/', trim($file)),
                '/'
            );

            /*
             * Dopuštamo samo postojeće priloge
             * iz direktorija pdfs.
             */
            if (
                ! str_starts_with($source, 'pdfs/')
                || str_contains($source, "\0")
                || preg_match(
                    '#(^|/)\.\.?(/|$)#',
                    $source
                ) === 1
            ) {
                throw new RuntimeException(
                    'Neispravna putanja prethodnog priloga.'
                );
            }

            if (isset($processedPaths[$source])) {
                continue;
            }

            $processedPaths[$source] = true;

            /*
             * Ovo nije provjera obaveznosti priloga.
             *
             * Provjerava se samo datoteka koja je već
             * evidentirana kao postojeći prilog u bazi.
             */
            if (! $publicDisk->exists($source)) {
                throw ValidationException::withMessages([
                    'pdf' =>
                        'Prethodni prilog nije pronađen: '
                        . basename($source)
                        . '. Novo ispitivanje nije spremljeno.',
                ]);
            }

            /*
             * Provjera stvarne putanje datoteke.
             */
            $root = realpath(
                $publicDisk->path('')
            );

            $resolvedPath = realpath(
                $publicDisk->path($source)
            );

            if (
                $root === false
                || $resolvedPath === false
                || ! is_file($resolvedPath)
                || ! str_starts_with(
                    $resolvedPath,
                    $root . DIRECTORY_SEPARATOR
                )
            ) {
                throw new RuntimeException(
                    'Nedopuštena putanja prethodnog priloga.'
                );
            }

            $destination =
                'inspection-histories/'
                . $ownerId . '/'
                . $module . '/'
                . $recordId . '/'
                . $batchId . '/'
                . Str::uuid() . '/'
                . $this->safeFileName(
                    basename($source)
                );

            $writtenFiles[] = [
                'disk' => 'local',
                'path' => $destination,
            ];

            $stream = $publicDisk->readStream(
                $source
            );

            if (! is_resource($stream)) {
                throw new RuntimeException(
                    'Nije moguće pročitati prethodni prilog.'
                );
            }

            try {
                $saved = $privateDisk->put(
                    $destination,
                    $stream
                );
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if (
                ! $saved
                || ! $privateDisk->exists($destination)
                || $privateDisk->size($destination)
                    !== $publicDisk->size($source)
            ) {
                throw new RuntimeException(
                    'Arhiviranje prethodnog priloga nije uspjelo.'
                );
            }

            $archivedFiles[] = $destination;
        }

        return $archivedFiles;
    }

    /*
     * Spremanje novih priloga.
     *
     * Zadržavamo postojeći public disk radi
     * kompatibilnosti s aktualnim prikazom,
     * izvozima i ostalim funkcionalnostima.
     */
    private function storeNewFiles(
        array $files,
        int $ownerId,
        string $module,
        int $recordId,
        string $batchId,
        array &$writtenFiles
    ): array {
        /*
         * Novo ispitivanje ne mora imati priloge.
         *
         * Ako korisnik nije dodao nijednu datoteku,
         * novo ispitivanje spremamo bez priloga.
         */
        if ($files === []) {
            return [];
        }

        $storedFiles = [];

        $disk = Storage::disk('public');

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                throw ValidationException::withMessages([
                    'pdf' => 'Neispravan prilog.',
                ]);
            }

            $originalName =
                $file->getClientOriginalName();

            $extension = strtolower(
                $file->getClientOriginalExtension()
            );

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

            $directory =
                'pdfs/inspection-renewals/'
                . $ownerId . '/'
                . $module . '/'
                . $recordId . '/'
                . $batchId . '/'
                . Str::uuid();

            $name = $this->safeFileName(
                $originalName
            );

            $expectedPath =
                $directory . '/' . $name;

            $writtenFiles[] = [
                'disk' => 'public',
                'path' => $expectedPath,
            ];

            $path = $file->storeAs(
                $directory,
                $name,
                ['disk' => 'public']
            );

            if (
                ! $path
                || $path !== $expectedPath
                || ! $disk->exists($expectedPath)
                || $disk->size($expectedPath)
                    !== (int) $file->getSize()
            ) {
                throw new RuntimeException(
                    'Spremanje novog priloga nije uspjelo.'
                );
            }

            $storedFiles[] = $expectedPath;
        }

        return $storedFiles;
    }

    /*
     * Normalizacija originalnog naziva.
     *
     * Jedinstvenost osigurava UUID direktorij,
     * a naziv ostaje prepoznatljiv korisniku.
     */
    private function safeFileName(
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

        $name = pathinfo(
            $originalName,
            PATHINFO_FILENAME
        );

        $name = Str::ascii($name);

        $name = preg_replace(
            '/[^A-Za-z0-9._-]+/',
            '-',
            $name
        ) ?? '';

        $name = trim($name, '.-_');

        $name = substr($name, 0, 120);

        if ($name === '') {
            $name = 'prilog';
        }

        if (! in_array(
            $extension,
            self::ALLOWED_EXTENSIONS,
            true
        )) {
            $extension = 'bin';
        }

        return $name . '.' . $extension;
    }

    /*
     * Čišćenje nakon neuspješne operacije.
     */
    private function cleanupWrittenFiles(
        array $writtenFiles
    ): void {
        foreach ($writtenFiles as $file) {
            try {
                $disk = Storage::disk(
                    $file['disk']
                );

                if ($disk->exists($file['path'])) {
                    if (! $disk->delete($file['path'])) {
                        throw new RuntimeException(
                            'Neuspjelo čišćenje privremenog priloga: '
                            . $file['path']
                        );
                    }
                }
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }
        }
    }
}