<?php

namespace App\Filament\Resources\Observations\Pages;

use App\Filament\Concerns\InteractsWithModulePagePermissions;
use App\Filament\Resources\Inspections\InspectionResource;
use App\Filament\Resources\Observations\ObservationResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\WorkLocation;
use App\Mail\ObservationNotificationMail;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use Filament\Notifications\Notification;
use App\Support\InspectionFindingPhotoStorage;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\QrCode;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Mail;
use Livewire\Attributes\Locked;
use App\Services\StorageQuotaService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateObservation extends CreateRecord
{
    use InteractsWithModulePagePermissions;

    protected static string $resource =
        ObservationResource::class;

    #[Locked]
    public ?string $returnInspectionEditUrl = null;

    #[Locked]
    public ?int $validatedInspectionFindingId = null;

    #[Locked]
    public ?int $validatedWorkLocationId = null;

    protected ?string $workLocationInheritanceNotice = null;

    public ?string $qrProblemToken = null;

    protected function getFormContentGrid(): ?array
    {
        return [
            'default' => 1,
            'lg' => 1,
        ];
    }

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }

    public function mount(): void
    {
        /*
        |--------------------------------------------------------------------------
        | Dozvola za kreiranje
        |--------------------------------------------------------------------------
        */

        if (
            $this->redirectIfMissingModulePermission(
                'create'
            )
        ) {
            return;
        }

        parent::mount();

        $this->qrProblemToken =
            filled(
                request()->query(
                    'qr_problem_token'
                )
            )
                ? (string)
                    request()->query(
                        'qr_problem_token'
                    )
                : null;

        $qrContext =
            $this->qrProblemToken
                ? $this
                    ->resolveQrProblemContextOrFail()
                : null;

        /*
        |--------------------------------------------------------------------------
        | Provjera nalaza nadzora
        |--------------------------------------------------------------------------
        |
        | inspection_finding_id dolazi iz URL-a i zato ga ne smijemo
        | prihvatiti bez provjere pripada li nadzor organizaciji
        | trenutnog korisnika.
        |
        */

        $requestedFindingId = request()->query('inspection_finding_id');

        if ($requestedFindingId !== null) {
            // A supplied ID must never silently become an ordinary observation.
            abort_unless(
                (is_int($requestedFindingId) || is_string($requestedFindingId))
                && preg_match('/^[1-9][0-9]*$/D', (string) $requestedFindingId) === 1,
                404
            );

            $findingId = filter_var(
                $requestedFindingId,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            abort_unless($findingId !== false, 404);

            abort_unless(
                InspectionResource::canUpdateModuleRecord(),
                403,
                'Nemate ovlasti za izmjenu nalaza nadzora.'
            );

            $finding = InspectionFinding::query()
                ->with('inspection')
                ->findOrFail($findingId);

            abort_unless(
                $finding->inspection !== null
                && InspectionResource::getEloquentQuery()
                    ->whereKey($finding->inspection_id)
                    ->exists(),
                404,
                'Nalaz nadzora nije dostupan.'
            );

            abort_if(
                filled($finding->observation_id),
                409,
                'Za ovaj nalaz već je kreirano zapažanje.'
            );

            $this->validatedInspectionFindingId = (int) $finding->id;

            /*
             * Lokaciju preuzimamo iz autoriziranog
             * nadzora, nikada iz URL parametra.
             */

            $this->validatedWorkLocationId =
                $this->resolveInheritedWorkLocationId(
                    $finding->inspection
                );

            $this->returnInspectionEditUrl = InspectionResource::getUrl(
                'edit',
                ['record' => $finding->inspection]
            );
        }
        /*
        |--------------------------------------------------------------------------
        | Provjera lokacije ili radilišta
        |--------------------------------------------------------------------------
        */

        $requestedWorkLocationId =
            request()->query('work_location_id');

        if ($requestedWorkLocationId !== null) {

            abort_if(
                $this->validatedInspectionFindingId !== null
                || $this->qrProblemToken !== null,
                404
            );

            abort_unless(
                (
                    is_int($requestedWorkLocationId)
                    || is_string($requestedWorkLocationId)
                )
                && preg_match(
                    '/^[1-9][0-9]*$/D',
                    (string) $requestedWorkLocationId
                ) === 1,
                404
            );

            $workLocationId = filter_var(
                $requestedWorkLocationId,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            abort_unless(
                $workLocationId !== false,
                404
            );

            $workLocation =
                $this->resolveWorkLocationOrFail(
                    $workLocationId
                );

            $this->validatedWorkLocationId =
                (int) $workLocation->getKey();
        }

        /*
        |--------------------------------------------------------------------------
        | Početno popunjavanje forme
        |--------------------------------------------------------------------------
        */

        $this->form->fill([
            /*
             * user_id iz URL-a namjerno se ne koristi.
             * Ownership će se postaviti preko
             * fillOwnershipData().
             */

            'incident_date' =>
                request()->query(
                    'incident_date'
                )
                ?? (
                    $qrContext
                        ? now()->toDateString()
                        : null
                ),

            'observation_type' =>
                request()->query(
                    'observation_type'
                )
                ?? (
                    $qrContext
                        ? 'Negative Observation'
                        : null
                ),

            'priority' =>
                request()->query(
                    'priority'
                ) ?? 'medium',

            'location' =>
                request()->query(
                    'location'
                )
                ?? (
                    $qrContext[
                        'location'
                    ]
                    ?? null
                ),

            'work_location_id' =>
                $this->validatedWorkLocationId,

            'item' =>
                request()->query(
                    'item'
                ),

            'potential_incident_type' =>
                request()->query(
                    'potential_incident_type'
                ),

           /*
            * Fotografija se dodaje isključivo kroz
            * FileUpload polje, nikada putem URL parametra.
            */
            'picture_path' => null,

            /*
             * Pomoćno polje kamere namjerno
             * počinje prazno.
             */
            'camera_picture' =>
                null,

            'action' =>
                request()->query(
                    'action'
                ),

            'responsible' =>
                request()->query(
                    'responsible'
                ),

            'notification_emails' =>
                request()->query(
                    'notification_emails'
                ),

            'target_date' =>
                request()->query(
                    'target_date'
                ),

            'status' =>
                request()->query(
                    'status'
                ) ?? 'Not started',

            'comments' =>
                request()->query(
                    'comments'
                ),
        ]);
    }

    protected function beforeCreate(): void
    {
        /*
        * Dodatna serverska provjera neposredno
        * prije spremanja zapažanja.
        */
        $this->haltIfMissingModulePermission(
            'create'
        );

        /*
        * Ako zapažanje nastaje iz nalaza nadzora,
        * nakon spremanja mijenjat će se i status
        * InspectionFinding zapisa.
        *
        * Zato ponovno provjeravamo update pravo
        * neposredno prije samog spremanja.
        */
        if ($this->validatedInspectionFindingId !== null) {
            abort_unless(
                InspectionResource::canUpdateModuleRecord(),
                403,
                'Nemate ovlasti za izmjenu nalaza nadzora.'
            );

            $finding = InspectionFinding::query()
                ->with('inspection')
                ->findOrFail($this->validatedInspectionFindingId);

            abort_unless(
                $finding->inspection !== null
                && InspectionResource::getEloquentQuery()
                    ->whereKey($finding->inspection_id)
                    ->exists(),
                404,
                'Nalaz nadzora nije dostupan.'
            );

            abort_if(
                filled($finding->observation_id),
                409,
                'Za ovaj nalaz već je kreirano zapažanje.'
            );
        }
    }

    protected function mutateFormDataBeforeCreate(
        array $data
    ): array {
        /*
        |--------------------------------------------------------------------------
        | Fotografija snimljena kamerom
        |--------------------------------------------------------------------------
        |
        | camera_picture je samo pomoćno polje forme.
        |
        | Ako je korisnik fotografirao novu sliku,
        | spremamo njen put u stvarno DB polje:
        |
        | picture_path
        |
        */

        if (
            ! empty(
                $data['camera_picture']
                ?? null
            )
        ) {
            $data['picture_path'] =
                $data['camera_picture'];
        }

        /*
         * camera_picture ne postoji u observations
         * tablici i zato ga obavezno uklanjamo.
         */
        unset(
            $data['camera_picture']
        );

        /*
        |--------------------------------------------------------------------------
        | Ownership
        |--------------------------------------------------------------------------
        |
        | Glavni korisnik i podkorisnik spremaju zapis
        | na ownerId organizacije.
        |
        */

        $data =
            ObservationResource::fillOwnershipData(
                $data
            );

        /*
        |--------------------------------------------------------------------------
        | Lokacija ili radilište
        |--------------------------------------------------------------------------
        */

        if (
            $this->validatedInspectionFindingId === null
            && $this->validatedWorkLocationId !== null
        ) {

            $workLocation =
                $this->resolveWorkLocationOrFail(
                    $this->validatedWorkLocationId
                );

            abort_unless(
                (int) ($data['user_id'] ?? 0)
                    === (int) $workLocation->user_id,
                403
            );

            $data['work_location_id'] =
                (int) $workLocation->getKey();
        }

        /*
        |--------------------------------------------------------------------------
        | QR izvor prijave
        |--------------------------------------------------------------------------
        |
        | Token se ponovno provjerava neposredno
        | prije spremanja.
        |
        | Ne vjerujemo ID-u ili source vrijednosti
        | iz browsera.
        |
        */

        if (
            filled(
                $this->qrProblemToken
            )
        ) {
            $qrContext =
                $this
                    ->resolveQrProblemContextOrFail();

            $data[
                'source'
            ] =
                'qr_public';

            $data[
                'source_qr_code_id'
            ] =
                $qrContext[
                    'qr_code_id'
                ];
        }

        /*
        |--------------------------------------------------------------------------
        | Zadane vrijednosti
        |--------------------------------------------------------------------------
        */

        if (
            blank(
                $data['priority']
                ?? null
            )
        ) {
            $data['priority'] =
                'medium';
        }

        if (
            blank(
                $data['status']
                ?? null
            )
        ) {
            $data['status'] =
                'Not started';
        }

        /*
        |--------------------------------------------------------------------------
        | E-mail adrese
        |--------------------------------------------------------------------------
        */

        $data['notification_emails'] =
            collect(
                $data[
                    'notification_emails'
                ] ?? []
            )
                ->map(
                    fn ($email): string =>
                        trim(
                            (string) $email
                        )
                )
                ->filter()
                ->unique()
                ->values()
                ->all();

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        $findingId = $this->validatedInspectionFindingId;

        if ($findingId === null) {
            return parent::handleRecordCreation($data);
        }

        $copiedPhotoPath = null;

        try {
            return DB::transaction(function () use (
                $findingId,
                $data,
                &$copiedPhotoPath
            ): Model {
                abort_unless(
                    InspectionResource::canUpdateModuleRecord(),
                    403
                );

                $ownerId = auth()->user()?->ownerId();

                abort_unless(
                    $ownerId !== null
                    && (int) ($data['user_id'] ?? 0) === (int) $ownerId,
                    403
                );

                /*
                 * Zaključavamo vlasnika organizacije prije
                 * ostalih zapisa, u skladu s postojećim
                 * transakcijskim pravilima lokacija.
                 */

                $owner = DB::table('users')
                    ->where('id', $ownerId)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                abort_unless($owner !== null, 403);

                /*
                 * Pronalazimo i zaključavamo pripadajući
                 * nadzor prije zaključavanja nalaza.
                 */

                $inspectionId = InspectionFinding::query()
                    ->whereKey($findingId)
                    ->value('inspection_id');

                abort_if($inspectionId === null, 404);

                $inspection =
                    InspectionResource::getEloquentQuery()
                        ->withoutTrashed()
                        ->whereKey($inspectionId)
                        ->where(
                            'inspections.user_id',
                            $ownerId
                        )
                        ->lockForUpdate()
                        ->firstOrFail();

                $finding = InspectionFinding::query()
                    ->where(
                        'inspection_id',
                        $inspection->getKey()
                    )
                    ->lockForUpdate()
                    ->findOrFail($findingId);

                $finding->setRelation(
                    'inspection',
                    $inspection
                );

                abort_if(
                    filled($finding->observation_id),
                    409,
                    'Za ovaj nalaz već je kreirano zapažanje.'
                );

                /*
                 * Poveznicu određujemo isključivo prema
                 * aktualnom stanju nadzora i lokacije.
                 *
                 * Vrijednost iz browsera se ne koristi.
                 */

                $data['work_location_id'] =
                    $this->resolveInheritedWorkLocationId(
                        $inspection,
                        true
                    );

                $this->workLocationInheritanceNotice = null;

                if (
                    $data['work_location_id'] === null
                    && (
                        $inspection->work_location_id !== null
                        || $this->validatedWorkLocationId !== null
                    )
                ) {
                    $this->workLocationInheritanceNotice =
                        'Zapažanje je kreirano bez povezivanja s lokacijom '
                        . 'jer lokacija nadzora više nije dostupna, '
                        . 'nije aktivna ili nemate potrebne ovlasti.';
                } elseif (
                    $data['work_location_id'] !== null
                    && $data['work_location_id']
                        !== $this->validatedWorkLocationId
                ) {
                    $this->workLocationInheritanceNotice =
                        'Zapažanje je povezano s aktualnom lokacijom nadzora.';
                }

                // Korisnikova vlastita fotografija ima prednost.
                if (
                    blank($data['picture_path'] ?? null)
                    && filled($finding->photo_path)
                ) {
                    $data['picture_path'] =
                        $this->copyFindingPhotoToPrivateStorage(
                            $finding,
                            (int) $ownerId,
                            $copiedPhotoPath
                        );
                }

                $observation = static::getModel()::create($data);

                $finding->update([
                    'observation_id' => $observation->getKey(),
                    'workflow_status' => 'converted_to_observation',
                ]);

                return $observation;
            });
        } catch (\Throwable $exception) {
            // Datotečni sustav nije dio DB transakcije.
            if ($copiedPhotoPath !== null) {
                Storage::disk('local')->delete($copiedPhotoPath);
            }

            throw $exception;
        }
    }

    private function copyFindingPhotoToPrivateStorage(
        InspectionFinding $finding,
        int $ownerId,
        ?string &$copiedPhotoPath
    ): string {
        $source = InspectionFindingPhotoStorage::relativePath(
            $finding->photo_path
        );

        if ($source === null) {
            throw ValidationException::withMessages([
                'data.picture_path' =>
                    'Putanja fotografije nalaza nije dopuštena.',
            ]);
        }

        // Resolve private first; retain read-only support for existing public photos.
        $file = InspectionFindingPhotoStorage::fullPath($source);

        if ($file === null) {
            throw ValidationException::withMessages([
                'data.picture_path' =>
                    'Izvorna fotografija nalaza nije dostupna.',
            ]);
        }

        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        $mime = mime_content_type($file) ?: '';
        $extension = $extensions[$mime] ?? null;
        $bytes = filesize($file);

        if (
            $extension === null
            || $bytes === false
            || $bytes <= 0
            || $bytes > 30 * 1024 * 1024
        ) {
            throw ValidationException::withMessages([
                'data.picture_path' =>
                    'Fotografija nalaza nije podržana ili je prevelika.',
            ]);
        }

        $quota = app(StorageQuotaService::class);
        $quotaMb = $quota->quotaMbForOwner($ownerId);

        if (
            $quotaMb > 0
            && (
                $quota->usedMbForOwner($ownerId)
                + $bytes / 1048576
            ) > $quotaMb
        ) {
            throw ValidationException::withMessages([
                'data.picture_path' =>
                    'Nema dovoljno slobodnog prostora za kopiranje fotografije nalaza.',
            ]);
        }

        $copiedPhotoPath =
            'observations/inspection-finding-'
            . $finding->getKey()
            . '-'
            . Str::random(24)
            . '.'
            . $extension;

        $stream = fopen($file, 'rb');

        if (! is_resource($stream)) {
            throw new \RuntimeException(
                'Nije moguće pročitati fotografiju nalaza.'
            );
        }

        try {
            $stored = Storage::disk('local')->put(
                $copiedPhotoPath,
                $stream
            );
        } finally {
            fclose($stream);
        }

        if (
            ! $stored
            || ! Storage::disk('local')->exists($copiedPhotoPath)
        ) {
            throw new \RuntimeException(
                'Nije moguće privatno spremiti fotografiju nalaza.'
            );
        }

        return $copiedPhotoPath;
    }

    protected function afterCreate(): void
    {
        if (filled($this->workLocationInheritanceNotice)) {

            Notification::make()
                ->title('Povezivanje s lokacijom')
                ->body($this->workLocationInheritanceNotice)
                ->warning()
                ->send();
        }
        /*
        |--------------------------------------------------------------------------
        | Automatsko slanje e-maila
        |--------------------------------------------------------------------------
        */

        $emails = collect(
            $this->record
                ->notification_emails
                ?? []
        )
            ->map(
                fn ($email): string =>
                    trim(
                        (string) $email
                    )
            )
            ->filter()
            ->unique()
            ->values()
            ->all();

        /*
         * Ako nije upisana nijedna adresa,
         * ništa se ne šalje.
         */
        if (empty($emails)) {
            return;
        }

        foreach (
            $emails
            as $email
        ) {
            Mail::to($email)->send(
                new ObservationNotificationMail(
                    $this->record
                )
            );
        }

        $this->record->updateQuietly([
            'notification_emails' =>
                $emails,

            'sent_at' =>
                now(),
        ]);
    }

    protected function getRedirectUrl(): string
    {
        if (
            filled(
                $this->returnInspectionEditUrl
            )
        ) {
            return $this
                ->returnInspectionEditUrl;
        }

        if (
            $this->validatedWorkLocationId !== null
            && WorkLocationResource::canViewAny()
        ) {
            $workLocation =
                WorkLocationResource::getEloquentQuery()
                    ->whereKey(
                        $this->validatedWorkLocationId
                    )
                    ->where(
                        'work_locations.user_id',
                        $this->record->user_id
                    )
                    ->first();

            if (
                $workLocation
                && WorkLocationResource::canView(
                    $workLocation
                )
            ) {
                return WorkLocationResource::getUrl(
                    'view',
                    ['record' => $workLocation]
                );
            }
        }

        return $this
            ->getResource()::getUrl(
                'index'
            );
    }
    protected function resolveWorkLocationOrFail(
        int $locationId
    ): WorkLocation {
        $user = auth()->user();

        abort_unless(
            $user
            && ! $user->isSuperAdmin()
            && WorkLocationResource::canViewAny(),
            403
        );

        $workLocation =
            WorkLocationResource::getEloquentQuery()
                ->whereKey($locationId)
                ->where(
                    'work_locations.user_id',
                    $user->ownerId()
                )
                ->firstOrFail();

        abort_unless(
            WorkLocationResource::canView($workLocation),
            403
        );

        abort_unless(
            $workLocation->isAvailableForAssignments(),
            404,
            'Lokacija nije aktivna ili dostupna.'
        );

        return $workLocation;
    }

        protected function resolveInheritedWorkLocationId(
        Inspection $inspection,
        bool $lockForUpdate = false
    ): ?int {

        $locationId = $inspection->work_location_id;

        if ($locationId === null) {
            return null;
        }

        $user = auth()->user();

        if (
            ! $user
            || $user->isSuperAdmin()
            || (int) $user->ownerId()
                !== (int) $inspection->user_id
            || ! WorkLocationResource::canViewAny()
        ) {
            return null;
        }

        $query =
            WorkLocationResource::getEloquentQuery()
                ->whereKey($locationId)
                ->where(
                    'work_locations.user_id',
                    $inspection->user_id
                );

        if ($lockForUpdate) {

            if (DB::connection()->transactionLevel() < 1) {
                throw new \RuntimeException(
                    'Work location inheritance requires a transaction.'
                );
            }

            $query->lockForUpdate();
        }

        $workLocation = $query->first();

        if (
            ! $workLocation instanceof WorkLocation
            || ! WorkLocationResource::canView($workLocation)
            || ! $workLocation->isAvailableForAssignments()
        ) {
            return null;
        }

        return (int) $workLocation->getKey();
    }

    protected function resolveQrProblemContextOrFail(): array
    {
        $user =
            auth()->user();

        abort_unless(
            $user,
            403
        );

        abort_if(
            $user->isSuperAdmin(),
            403,
            'Superadministrator ne kreira zapažanja u ime organizacije.'
        );

        abort_unless(
            filled(
                $this->qrProblemToken
            ),
            404
        );

        $qrCode =
            QrCode::query()
                ->where(
                    'token',
                    $this->qrProblemToken
                )
                ->where(
                    'is_active',
                    true
                )
                ->whereIn(
                    'type',
                    [
                        'machine',
                        'miscellaneous',
                    ]
                )
                ->firstOrFail();

        abort_unless(
            (int) $qrCode->owner_id
                ===
            (int) $user->ownerId(),
            403,
            'QR kod ne pripada vašoj organizaciji.'
        );

        if (
            $qrCode->type
            === 'machine'
        ) {
            abort_unless(
                $qrCode->qrable_type
                    === Machine::class,
                404
            );

            $machine =
                Machine::query()
                    ->whereKey(
                        $qrCode->qrable_id
                    )
                    ->where(
                        'user_id',
                        $qrCode->owner_id
                    )
                    ->whereNull(
                        'deleted_at'
                    )
                    ->firstOrFail();

            return [
                'qr_code_id' =>
                    (int) $qrCode->id,

                'type' =>
                    'machine',

                'name' =>
                    $machine->name,

                'location' =>
                    $machine->location,
            ];
        }

        abort_unless(
            $qrCode->type
                === 'miscellaneous',
            404
        );

        abort_unless(
            $qrCode->qrable_type
                === Miscellaneous::class,
            404
        );

        $miscellaneous =
            Miscellaneous::query()
                ->whereKey(
                    $qrCode->qrable_id
                )
                ->where(
                    'user_id',
                    $qrCode->owner_id
                )
                ->whereNull(
                    'deleted_at'
                )
                ->firstOrFail();

        return [
            'qr_code_id' =>
                (int) $qrCode->id,

            'type' =>
                'miscellaneous',

            'name' =>
                $miscellaneous->name,

            'location' =>
                null,
        ];
    }
}