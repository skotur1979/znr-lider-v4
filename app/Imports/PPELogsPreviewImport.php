<?php

namespace App\Imports;

use App\Filament\Resources\PPELogs\PPELogResource;
use App\Models\Employee;
use App\Models\PPEEquipment;
use App\Models\PPEItem;
use App\Models\PPELog;
use App\Services\ExcelImport\ImportPreviewResult;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class PPELogsPreviewImport extends PPELogsImport
{
    private array $confirmedLogs = [];

    public function __construct(
        int $ownerId,
        private ImportPreviewResult $previewResult
    ) {
        parent::__construct($ownerId);
    }

    /*
    |--------------------------------------------------------------------------
    | Excel zaglavlje
    |--------------------------------------------------------------------------
    */

    private const HEADERS = [
        'oib' => [
            'oib',
        ],

        'equipment_name' => [
            'naziv ozo',
            'naziv',
            'ozo',
        ],

        'standard' => [
            'hrn en',
            'hrn en norma',
            'norma',
            'standard',
            'hrn en / norma',
        ],

        'size' => [
            'velicina',
        ],

        'duration_months' => [
            'rok mjeseci',
            'rok uporabe mjeseci',
            'rok upotrebe mjeseci',
            'rok uporabe mj',
            'trajanje mjeseci',
            'rok uporabe (mjeseci)',
            'rok upotrebe (mjeseci)',
        ],

        'issue_date' => [
            'datum izdavanja',
            'izdano',
            'datum izdano',
        ],

        'return_date' => [
            'datum vracanja',
            'vraceno',
            'datum povrata',
        ],
    ];

    /*
    |--------------------------------------------------------------------------
    | Pregled Excel datoteke
    |--------------------------------------------------------------------------
    */

    public function collection(
        Collection $rows
    ): void {
        $this->previewResult->beginSheet();

        $headerRowIndex = null;
        $headerMap = [];

        foreach (
            $rows->take(10)
            as $index => $row
        ) {
            $map = [];
            $duplicates = [];

            foreach (
                collect($row)->values()
                as $column => $value
            ) {
                $normalized =
                    $this->normalizeHeader($value);

                foreach (
                    self::HEADERS
                    as $field => $aliases
                ) {
                    if (
                        ! in_array(
                            $normalized,
                            $aliases,
                            true
                        )
                    ) {
                        continue;
                    }

                    if (
                        array_key_exists(
                            $field,
                            $map
                        )
                    ) {
                        $duplicates[] = $field;
                    } else {
                        $map[$field] =
                            (int) $column;
                    }

                    break;
                }
            }

            if (
                ! array_key_exists('oib', $map)
                || ! array_key_exists(
                    'equipment_name',
                    $map
                )
                || ! array_key_exists(
                    'issue_date',
                    $map
                )
            ) {
                continue;
            }

            $headerRowIndex = (int) $index;
            $headerMap = $map;

            if ($duplicates !== []) {
                $this->previewResult->add(
                    $headerRowIndex + 1,
                    'file_error',
                    'Excel sadrži više stupaca za isto polje: '
                    . implode(
                        ', ',
                        array_unique($duplicates)
                    )
                    . '.'
                );

                return;
            }

            break;
        }

        if ($headerRowIndex === null) {
            $this->previewResult->add(
                0,
                'file_error',
                'U prvih 10 redaka nije pronađeno ispravno zaglavlje. '
                . 'Obavezni stupci su OIB, Naziv OZO i Datum izdavanja.'
            );

            return;
        }

        foreach (
            $rows->slice($headerRowIndex + 1)
            as $index => $row
        ) {
            $values = collect($row)->values();

            if (
                $values->every(
                    fn ($value): bool =>
                        blank($value)
                )
            ) {
                continue;
            }

            $rowNumber = (int) $index + 1;

            $name = $this->cleanText(
                $this->cell(
                    $values,
                    $headerMap,
                    'equipment_name'
                )
            );

            try {
                $this->previewRow(
                    $rowNumber,
                    $values,
                    $headerMap
                );
            } catch (DomainException $e) {
                $this->previewResult->add(
                    $rowNumber,
                    'error',
                    $e->getMessage(),
                    $name !== ''
                        ? $name
                        : null
                );
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Priprema jednog zaduženja
    |--------------------------------------------------------------------------
    */

    private function previewRow(
        int $rowNumber,
        Collection $values,
        array $headerMap
    ): void {
        $oib = preg_replace(
            '/\s+/u',
            '',
            trim(
                (string) $this->cell(
                    $values,
                    $headerMap,
                    'oib'
                )
            )
        );

        $equipmentName = $this->cleanText(
            $this->cell(
                $values,
                $headerMap,
                'equipment_name'
            )
        );

        $standard = $this->cleanText(
            $this->cell(
                $values,
                $headerMap,
                'standard'
            )
        );

        $size = trim(
            (string) $this->cell(
                $values,
                $headerMap,
                'size'
            )
        );

        $rawDuration = trim(
            (string) $this->cell(
                $values,
                $headerMap,
                'duration_months'
            )
        );

        $rawIssueDate = $this->cell(
            $values,
            $headerMap,
            'issue_date'
        );

        $rawReturnDate = $this->cell(
            $values,
            $headerMap,
            'return_date'
        );

        if ($oib === '') {
            throw new DomainException(
                'Nedostaje OIB zaposlenika.'
            );
        }

        if (mb_strlen($oib) > 191) {
            throw new DomainException(
                'OIB zaposlenika nije ispravan.'
            );
        }

        if ($equipmentName === '') {
            throw new DomainException(
                'Nedostaje naziv OZO.'
            );
        }

        if (mb_strlen($equipmentName) > 191) {
            throw new DomainException(
                'Naziv OZO smije sadržavati najviše 191 znak.'
            );
        }

        if (mb_strlen($standard) > 191) {
            throw new DomainException(
                'Norma smije sadržavati najviše 191 znak.'
            );
        }

        if (mb_strlen($size) > 20) {
            throw new DomainException(
                'Veličina smije sadržavati najviše 20 znakova.'
            );
        }

        $issueDate = $this->parseDate(
            $rawIssueDate
        );

        if (! $issueDate) {
            throw new DomainException(
                'Nedostaje ili nije ispravan datum izdavanja.'
            );
        }

        $returnDate = $this->parseDate(
            $rawReturnDate
        );

        if (
            filled($rawReturnDate)
            && ! $returnDate
        ) {
            throw new DomainException(
                'Datum vraćanja nije ispravan.'
            );
        }

        $durationMonths = null;

        if ($rawDuration !== '') {
            if (
                ! is_numeric($rawDuration)
                || ! is_finite(
                    (float) $rawDuration
                )
                || floor(
                    (float) $rawDuration
                ) !== (float) $rawDuration
                || (float) $rawDuration < 0
                || (float) $rawDuration > 120
            ) {
                throw new DomainException(
                    'Rok uporabe mora biti cijeli broj od 0 do 120 mjeseci.'
                );
            }

            $durationMonths =
                (int) $rawDuration;
        }

        /*
         * Zaposlenik mora pripadati trenutačnoj
         * organizaciji i ne smije biti arhiviran.
         */
        $employee = $this->resolveEmployee(
            $oib
        );

        $employeeOib = $this->employeeOib(
            $employee
        );

        if ($employeeOib === '') {
            throw new DomainException(
                'Pronađeni zaposlenik nema ispravan OIB.'
            );
        }

        $parentData = [
            'user_last_name' => $employee->name,
            'workplace' => $employee->workplace,
            'organization_unit' =>
                $employee->organization_unit,
        ];

        foreach ($parentData as $value) {
            if (
                $value !== null
                && mb_strlen(
                    (string) $value
                ) > 191
            ) {
                throw new DomainException(
                    'Podaci zaposlenika prelaze dopuštenu duljinu polja Upisnika OZO.'
                );
            }
        }

        if (blank($parentData['user_last_name'])) {
            throw new DomainException(
                'Pronađeni zaposlenik nema upisano ime i prezime.'
            );
        }

        /*
         * Koristimo postojeće pravilo za traženje
         * aktivne opreme u Registru OZO.
         */
        $equipment = $this->findEquipment(
            $equipmentName,
            $standard
        );

        /*
         * Jedan Upisnik po OIB-u unutar organizacije.
         *
         * Arhivirani i nejednoznačni zapisi
         * ne smiju se automatski mijenjati.
         */
        $logs = PPELog::withTrashed()
            ->where(
                'user_id',
                $this->ownerId
            )
            ->where(
                'user_oib',
                $employeeOib
            )
            ->orderBy('id')
            ->limit(2)
            ->get();

        if ($logs->count() > 1) {
            throw new DomainException(
                'Postoji više Upisnika OZO za istog zaposlenika. '
                . 'Potrebna je ručna provjera.'
            );
        }

        $log = $logs->first();

        if ($log?->trashed()) {
            throw new DomainException(
                'Upisnik OZO zaposlenika je arhiviran.'
            );
        }

        $item = null;

        if ($log) {
            if (! PPELogResource::canEdit($log)) {
                throw new DomainException(
                    'Nemate dopuštenje za uređivanje ovog Upisnika OZO.'
                );
            }

            $matches = $this->itemIdentityQuery(
                (int) $log->getKey(),
                $issueDate->toDateString(),
                $size,
                $equipmentName,
                $equipment
                    ? (int) $equipment->getKey()
                    : null
            )
                ->orderBy('id')
                ->limit(2)
                ->get();

            if ($matches->count() > 1) {
                throw new DomainException(
                    'Pronađeno je više postojećih zaduženja '
                    . 's istim identifikatorom. Potrebna je ručna provjera.'
                );
            }

            $item = $matches->first();

            if ($item?->trashed()) {
                throw new DomainException(
                    'Isto zaduženje OZO postoji među arhiviranim zapisima.'
                );
            }
        }

        /*
         * Ako zaduženje već ima vezu s Registrom,
         * ne smijemo je izgubiti samo zato što je
         * oprema kasnije deaktivirana.
         */
        $linkedEquipment = null;

        if ($item && $item->ppe_equipment_id) {
            $linkedEquipment =
                PPEEquipment::query()
                    ->where(
                        'user_id',
                        $this->ownerId
                    )
                    ->whereKey(
                        $item->ppe_equipment_id
                    )
                    ->first();

            if (! $linkedEquipment) {
                throw new DomainException(
                    'Postojeće zaduženje povezano je s opremom '
                    . 'koja nije dostupna ovoj organizaciji.'
                );
            }

            if (
                $equipment
                && (int) $equipment->getKey()
                    !== (int) $linkedEquipment->getKey()
            ) {
                throw new DomainException(
                    'Postojeće zaduženje povezano je s drugim zapisom Registra OZO.'
                );
            }
        }

        $finalEquipment =
            $equipment ?? $linkedEquipment;

        /*
         * Za postojeći zapis prazna opcionalna
         * polja čuvaju postojeće podatke.
         *
         * Za novi zapis prazan rok ili nula
         * koriste rok iz aktivnog Registra OZO.
         */
        if ($durationMonths === null) {
            if ($item) {
                $durationMonths =
                    $item->duration_months;
            } else {
                $durationMonths =
                    (int) (
                        $equipment?->duration_months
                        ?? 0
                    );
            }
        } elseif ($durationMonths === 0) {
            $durationMonths =
                (int) (
                    $equipment?->duration_months
                    ?? 0
                );
        }

        if (
            $durationMonths !== null
            && (
                $durationMonths < 0
                || $durationMonths > 120
            )
        ) {
            throw new DomainException(
                'Rok uporabe OZO nije unutar dopuštenog raspona.'
            );
        }

        $finalDuration =
            $durationMonths > 0
                ? (int) $durationMonths
                : null;

        /*
         * Prazan datum vraćanja ne poništava
         * prethodno evidentirani povrat.
         */
        $finalReturnDate =
            $returnDate?->toDateString()
            ?? $item?->return_date?->toDateString();

        if (
            $finalReturnDate !== null
            && $finalReturnDate
                < $issueDate->toDateString()
        ) {
            throw new DomainException(
                'Datum vraćanja ne može biti prije datuma izdavanja.'
            );
        }

        $finalStandard =
            $standard !== ''
                ? $standard
                : (
                    $item
                        ? $item->standard
                        : $equipment?->standard
                );

        $finalName =
            $equipment?->name
            ?? $item?->equipment_name
            ?? $equipmentName;

        if (
            mb_strlen(
                (string) $finalName
            ) > 191
            || mb_strlen(
                (string) $finalStandard
            ) > 191
        ) {
            throw new DomainException(
                'Naziv ili norma iz Registra OZO prelaze dopuštenu duljinu.'
            );
        }

        /*
         * Zadržavamo postojeći izračun roka
         * uporabe iz starog PPELogsImporta.
         */
        $endDate =
            $finalReturnDate !== null
                ? null
                : (
                    $finalDuration !== null
                        ? $issueDate
                            ->copy()
                            ->addMonths($finalDuration)
                            ->toDateString()
                        : null
                );

        $data = [
            'ppe_equipment_id' =>
                $finalEquipment?->getKey(),

            'equipment_name' =>
                $finalName,

            'standard' =>
                $finalStandard,

            'duration_months' =>
                $finalDuration,

            'end_date' =>
                $endDate,

            'return_date' =>
                $finalReturnDate,
        ];

        /*
         * Duplikate tražimo kroz sve listove iste
         * datoteke, ne samo unutar trenutnog lista.
         *
         * Invalidan redak ne smije zauzeti
         * identifikatore sljedećeg ispravnog retka.
         */
        $identityBase = [
            (int) $employee->getKey(),
            $issueDate->toDateString(),
            $this->normalizeIdentity($size),
        ];

        $identities = [
            'ppe-item-name:'
            . serialize([
                $identityBase,
                $this->normalizeIdentity(
                    $equipmentName
                ),
            ]),
        ];

        if ($finalEquipment) {
            $identities[] =
                'ppe-item-registry:'
                . serialize([
                    $identityBase,
                    (int) $finalEquipment->getKey(),
                ]);
        }

        if ($item) {
            $identities[] =
                'ppe-existing-item:'
                . $item->getKey();
        }

        if (
            ! $this->previewResult
                ->claimIdentities(
                    $identities
                )
        ) {
            $this->previewResult->add(
                $rowNumber,
                'duplicate',
                'Isto zaduženje zaposlenika već se pojavljuje u Excel datoteci.',
                $equipmentName
            );

            return;
        }

        /*
         * Kontekst služi za provjeru stanja baze
         * prilikom potvrde uvoza.
         *
         * Ne sprema se u bazu tijekom pregleda.
         */
        $context = [
            'owner_id' =>
                $this->ownerId,

            'employee_id' =>
                (int) $employee->getKey(),

            'employee_oib' =>
                $employeeOib,

            'employee_original' =>
                $employee->getRawOriginal(),

            'parent_data' =>
                $parentData,

            'log_original' =>
                $log?->getRawOriginal(),

            'equipment_original' =>
                $finalEquipment?->getRawOriginal(),

            'registry_id' =>
                $equipment
                    ? (int) $equipment->getKey()
                    : null,

            'excel_name' =>
                $equipmentName,

            'issue_date' =>
                $issueDate->toDateString(),

            'size' =>
                $size,

            'manual_equipment' =>
                $finalEquipment === null,
        ];

        $rowLabel =
            $employee->name
            . ' – '
            . $equipmentName;

        if (! $item) {
            $data['issue_date'] =
                $issueDate->toDateString();

            $data['size'] =
                $size !== ''
                    ? $size
                    : null;

            $this->previewResult->planCreate(
                $data,
                $context
            );

            $this->previewResult->add(
                $rowNumber,
                'new',
                $finalEquipment
                    ? 'Novo zaduženje OZO.'
                    : 'Novo zaduženje ručno definirane OZO.',
                $rowLabel
            );

            return;
        }

        /*
         * Pregled promjena bez spremanja modela.
         *
         * Ako se mijenjaju samo podaci zaposlenika
         * u Upisniku, red također zahtijeva ažuriranje.
         */
        $log->fill($parentData);

        $parentChanged =
            $log->isDirty();

        $item->fill($data);

        $changes =
            $item->getDirty();

        if (
            $changes === []
            && ! $parentChanged
        ) {
            $this->previewResult->planUnchanged(
                (int) $item->getKey(),
                $item->getRawOriginal(),
                $context
            );

            $this->previewResult->add(
                $rowNumber,
                'unchanged',
                'Zaduženje je već upisano i nema promjena.',
                $rowLabel
            );

            return;
        }

        $this->previewResult->planUpdate(
            (int) $item->getKey(),
            $changes,
            $item->getRawOriginal(),
            $context
        );

        $this->previewResult->add(
            $rowNumber,
            'update',
            'Postojeće zaduženje ili podaci zaposlenika bit će ažurirani.',
            $rowLabel
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Pronalaženje zaposlenika
    |--------------------------------------------------------------------------
    */

    private function resolveEmployee(
        string $oib
    ): Employee {
        $table =
            (new Employee())->getTable();

        $hasUpper = Schema::hasColumn(
            $table,
            'OIB'
        );

        $hasLower = Schema::hasColumn(
            $table,
            'oib'
        );

        if (! $hasUpper && ! $hasLower) {
            throw new DomainException(
                'U tablici zaposlenika nije pronađen stupac OIB.'
            );
        }

        $employees = Employee::query()
            ->where(
                'user_id',
                $this->ownerId
            )
            ->where(
                function (
                    Builder $query
                ) use (
                    $oib,
                    $hasUpper,
                    $hasLower
                ): void {
                    if ($hasUpper) {
                        $query->orWhere(
                            'OIB',
                            $oib
                        );
                    }

                    if ($hasLower) {
                        $query->orWhere(
                            'oib',
                            $oib
                        );
                    }
                }
            )
            ->orderBy('id')
            ->limit(2)
            ->get();

        if ($employees->isEmpty()) {
            throw new DomainException(
                'Zaposlenik s navedenim OIB-om nije pronađen u ovoj organizaciji.'
            );
        }

        if ($employees->count() > 1) {
            throw new DomainException(
                'Više zaposlenika ima isti OIB. Potrebna je ručna provjera.'
            );
        }

        return $employees->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Identitet pojedinačnog zaduženja
    |--------------------------------------------------------------------------
    */

    private function itemIdentityQuery(
        int $logId,
        string $issueDate,
        string $size,
        string $equipmentName,
        ?int $registryId
    ): Builder {
        $query = PPEItem::withTrashed()
            ->where(
                'personal_protective_equipment_log_id',
                $logId
            )
            ->whereDate(
                'issue_date',
                $issueDate
            );

        if ($size === '') {
            $query->where(
                function (
                    Builder $query
                ): void {
                    $query
                        ->whereNull('size')
                        ->orWhere('size', '');
                }
            );
        } else {
            $query->where(
                'size',
                $size
            );
        }

        /*
         * Zaštita od dupliciranja povijesnog OZO
         * nakon deaktivacije zapisa u Registru.
         */
        $query->where(
            function (
                Builder $query
            ) use (
                $registryId,
                $equipmentName
            ): void {
                $query->where(
                    'equipment_name',
                    $equipmentName
                );

                if ($registryId !== null) {
                    $query->orWhere(
                        'ppe_equipment_id',
                        $registryId
                    );
                }
            }
        );

        return $query;
    }

    /*
    |--------------------------------------------------------------------------
    | Zaključavanje povezanih zapisa
    |--------------------------------------------------------------------------
    */

    public static function lockRelatedRecords(
        int $ownerId
    ): void {
        Employee::withTrashed()
            ->where(
                'user_id',
                $ownerId
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        PPEEquipment::query()
            ->where(
                'user_id',
                $ownerId
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        PPEItem::withTrashed()
            ->whereIn(
                'personal_protective_equipment_log_id',
                PPELog::withTrashed()
                    ->where(
                        'user_id',
                        $ownerId
                    )
                    ->select('id')
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /*
    |--------------------------------------------------------------------------
    | Potvrda i spremanje
    |--------------------------------------------------------------------------
    */

    public function applyOperation(
        array $operation,
        string $mode,
        array &$counts
    ): void {
        $type = $operation['type'];

        if ($type === 'unchanged') {
            return;
        }

        if (
            $type === 'update'
            && $mode === 'new_only'
        ) {
            $counts['skipped']++;

            return;
        }

        if (
            ! in_array(
                $type,
                ['create', 'update'],
                true
            )
        ) {
            throw new DomainException(
                'Nepoznata operacija uvoza Upisnika OZO.'
            );
        }

        $user = Auth::user();

        abort_unless(
            $user
            && ! $user->isSuperAdmin()
            && (int) $user->ownerId()
                === $this->ownerId
            && PPELogResource::canCreate()
            && PPELogResource::allowsModulePermission(
                'update'
            )
            && $user->hasModulePermission(
                'ppe_logs',
                'create'
            )
            && $user->hasModulePermission(
                'ppe_logs',
                'update'
            ),
            403
        );

        $context =
            $operation['context'] ?? [];

        if (
            (int) ($context['owner_id'] ?? 0)
                !== $this->ownerId
        ) {
            abort(403);
        }

        /*
         * Ponovna provjera zaposlenika.
         */
        $employee = $this->resolveEmployee(
            $context['employee_oib']
        );

        if (
            (int) $employee->getKey()
                !== (int) $context['employee_id']
            || $employee->getRawOriginal()
                !== $context['employee_original']
        ) {
            throw new DomainException(
                'Podaci zaposlenika promijenjeni su nakon pregleda.'
            );
        }

        /*
         * Ponovna provjera veze s Registrom OZO.
         */
        $equipmentOriginal =
            $context['equipment_original']
            ?? null;

        if ($equipmentOriginal !== null) {
            $equipment =
                PPEEquipment::query()
                    ->where(
                        'user_id',
                        $this->ownerId
                    )
                    ->whereKey(
                        $equipmentOriginal['id']
                    )
                    ->lockForUpdate()
                    ->first();

            if (
                ! $equipment
                || $equipment->getRawOriginal()
                    !== $equipmentOriginal
            ) {
                throw new DomainException(
                    'Podaci Registra OZO promijenjeni su nakon pregleda.'
                );
            }
        }

        $log = $this->resolveLogForConfirmation(
            $context,
            $mode,
            $counts
        );

        $matches = $this->itemIdentityQuery(
            (int) $log->getKey(),
            $context['issue_date'],
            $context['size'],
            $context['excel_name'],
            $context['registry_id']
        )
            ->orderBy('id')
            ->lockForUpdate()
            ->limit(2)
            ->get();

        $data = array_intersect_key(
            $operation['data'],
            array_flip([
                'ppe_equipment_id',
                'equipment_name',
                'standard',
                'duration_months',
                'end_date',
                'return_date',
            ])
        );

        /*
         * Vlasništvo, identitet roditelja i potpisi
         * nikada nisu predmet Excel ažuriranja.
         */
        if ($type === 'create') {
            if ($matches->isNotEmpty()) {
                throw new DomainException(
                    'Zaduženje već postoji. Ponovite pregled.'
                );
            }

            $data['issue_date'] =
                $context['issue_date'];

            $data['size'] =
                $context['size'] !== ''
                    ? $context['size']
                    : null;

            $log->items()->create($data);

            $counts['created']++;
        } else {
            if (
                $matches->count() !== 1
                || $matches->first()->trashed()
                || (int) $matches->first()->getKey()
                    !== (int) $operation['id']
                || $matches->first()->getRawOriginal()
                    !== $operation['original']
            ) {
                throw new DomainException(
                    'Postojeće zaduženje promijenjeno je nakon pregleda.'
                );
            }

            $item = $matches->first();

            if ($data !== []) {
                $item->update($data);
            }

            $counts['updated']++;
        }

        if (
            $context['manual_equipment']
            ?? false
        ) {
            $counts['manual_equipment']++;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Jedan Upisnik za sva zaduženja zaposlenika
    |--------------------------------------------------------------------------
    */

    private function resolveLogForConfirmation(
        array $context,
        string $mode,
        array &$counts
    ): PPELog {
        $oib =
            (string) $context['employee_oib'];

        /*
         * Više redaka iz iste datoteke mora
         * koristiti isti roditeljski zapis.
         */
        if (
            isset(
                $this->confirmedLogs[$oib]
            )
        ) {
            return $this->confirmedLogs[$oib];
        }

        $matches = PPELog::withTrashed()
            ->where(
                'user_id',
                $this->ownerId
            )
            ->where(
                'user_oib',
                $oib
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->limit(2)
            ->get();

        if ($matches->count() > 1) {
            throw new DomainException(
                'Pronađeno je više Upisnika OZO istog zaposlenika.'
            );
        }

        $log = $matches->first();

        $original =
            $context['log_original']
            ?? null;

        if ($original === null) {
            if ($log) {
                throw new DomainException(
                    'Upisnik OZO nastao je nakon pregleda. Ponovite pregled.'
                );
            }

            $log = PPELog::create([
                'user_id' =>
                    $this->ownerId,

                'user_oib' =>
                    $oib,

                'user_last_name' =>
                    $context['parent_data']['user_last_name'],

                'workplace' =>
                    $context['parent_data']['workplace'],

                'organization_unit' =>
                    $context['parent_data']['organization_unit'],
            ]);

            $counts['logs_created']++;
        } else {
            if (
                ! $log
                || $log->trashed()
                || $log->getRawOriginal()
                    !== $original
            ) {
                throw new DomainException(
                    'Upisnik OZO promijenjen je nakon pregleda.'
                );
            }

            abort_unless(
                PPELogResource::canEdit($log),
                403
            );

            /*
             * Postojeće podatke zaposlenika u
             * Upisniku osvježavamo samo ako je
             * korisnik dopuštio ažuriranje.
             */
            if ($mode === 'new_and_update') {
                $log->fill(
                    $context['parent_data']
                );

                if ($log->isDirty()) {
                    $log->save();

                    $counts['logs_updated']++;
                }
            }
        }

        $this->confirmedLogs[$oib] = $log;

        return $log;
    }

    /*
    |--------------------------------------------------------------------------
    | Pomoćne metode
    |--------------------------------------------------------------------------
    */

    private function cell(
        Collection $values,
        array $headerMap,
        string $field
    ): mixed {
        if (
            ! array_key_exists(
                $field,
                $headerMap
            )
        ) {
            return null;
        }

        return $values->get(
            $headerMap[$field]
        );
    }

    private function cleanText(
        mixed $value
    ): string {
        return trim(
            preg_replace(
                '/\s+/u',
                ' ',
                (string) ($value ?? '')
            )
        );
    }

    private function normalizeIdentity(
        string $value
    ): string {
        return Str::lower(
            Str::ascii(
                $this->cleanText($value)
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Stroga provjera datuma
    |--------------------------------------------------------------------------
    |
    | Sprječava automatsko pretvaranje datuma poput
    | 31.02.2027. u neki datum tijekom ožujka.
    |
    */

    protected function parseDate(
        mixed $value
    ): ?Carbon {
        if ($value instanceof \DateTimeInterface) {
    return Carbon::instance($value)
        ->startOfDay();
        }

        if (
            $value === null
            || trim((string) $value) === ''
        ) {
            return null;
        }

        if (is_numeric($value)) {
            $serial = (float) $value;

            if (
                ! is_finite($serial)
                || $serial <= 0
                || $serial >= 2958466
            ) {
                return null;
            }

            try {
                $date = Carbon::instance(
                    ExcelDate::excelToDateTimeObject(
                        $serial
                    )
                )->startOfDay();

                return $date->year >= 1000
                    && $date->year <= 9999
                        ? $date
                        : null;
            } catch (\Throwable) {
                return null;
            }
        }

        $text = trim((string) $value);

        /*
         * ISO datum: 2027-12-18.
         */
        if (
            preg_match(
                '/^(\d{4})-(\d{1,2})-(\d{1,2})$/D',
                $text,
                $matches
            )
        ) {
            $year = (int) $matches[1];
            $month = (int) $matches[2];
            $day = (int) $matches[3];
        } elseif (
            preg_match(
                '/^(\d{1,2})([.\/-])(\d{1,2})\2(\d{4}|\d{2})\.?$/D',
                $text,
                $matches
            )
        ) {
            $day = (int) $matches[1];
            $month = (int) $matches[3];
            $year = (int) $matches[4];

            if (strlen($matches[4]) === 2) {
                $year += $year <= 69
                    ? 2000
                    : 1900;
            }
        } else {
            return null;
        }

        if (
            $year < 1000
            || $year > 9999
            || ! checkdate(
                $month,
                $day,
                $year
            )
        ) {
            return null;
        }

        return Carbon::create(
            $year,
            $month,
            $day,
            0,
            0,
            0
        );
    }
}