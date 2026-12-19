<?php

namespace App\Imports;

use App\Models\Employee;
use App\Models\EmployeeCertificate;
use App\Services\ExcelImport\ImportPreviewResult;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class EmployeesPreviewImport extends EmployeesImport
{
    private array $acceptedEmployees = [];

    public function __construct(
        private ?ImportPreviewResult $previewResult = null
    ) {
        parent::__construct();
    }

    /*
    |--------------------------------------------------------------------------
    | Existing Excel template
    |--------------------------------------------------------------------------
    */

    private const TEXT_FIELDS = [
        'name' => 'ime_i_prezime',
        'job_title' => 'zanimanje',
        'education' => 'skolska_sprema',
        'place_of_birth' => 'datum_i_mjesto_rodenja',
        'name_of_parents' => 'ime_oca_majke',
        'address' => 'adresa',
        'gender' => 'spol',
        'OIB' => 'oib',
        'phone' => 'telefon',
        'email' => 'email',
        'workplace' => 'radno_mjesto',
        'organization_unit' => 'organizacijska_jedinica',
        'contract_type' => 'vrsta_ugovora',
        'article' => 'clanak_3_tocke',
        'remark' => 'napomena',
    ];

    private const DATE_FIELDS = [
        'employeed_at' => 'datum_zaposlenja',
        'contract_ended_at' => 'datum_prekida_ugovora',
        'medical_examination_valid_from' => 'lijecnicki_pregled_od',
        'medical_examination_valid_until' => 'lijecnicki_pregled_do',
        'occupational_safety_valid_from' => 'znr_od',
        'fire_protection_valid_from' => 'zop_od',
        'fire_protection_statement_at' => 'zop_izjava_od',
        'evacuation_valid_from' => 'evakuacija_od',
        'first_aid_valid_from' => 'prva_pomoc_od',
        'toxicology_valid_from' => 'toksikologija_od',
        'toxicology_valid_until' => 'toksikologija_do',
        'handling_flammable_materials_valid_from' => 'rukovanje_zapaljivim_tvarima_od',
        'handling_flammable_materials_valid_until' => 'rukovanje_zapaljivim_tvarima_do',
        'employers_authorization_valid_from' => 'ovlastenik_poslodavca_od',
        'employers_authorization_valid_until' => 'ovlastenik_poslodavca_do',
    ];

    /*
    |--------------------------------------------------------------------------
    | Database limits
    |--------------------------------------------------------------------------
    */

    private const TEXT_LIMITS = [
        'name' => 191,
        'job_title' => 191,
        'education' => 191,
        'place_of_birth' => 191,
        'name_of_parents' => 191,
        'address' => 512,
        'gender' => 191,
        'OIB' => 32,
        'phone' => 50,
        'email' => 191,
        'workplace' => 191,
        'organization_unit' => 191,
        'contract_type' => 191,
        'article' => 256,
        'remark' => 1000,
    ];

    /*
    |--------------------------------------------------------------------------
    | Read-only preview
    |--------------------------------------------------------------------------
    */

    public function collection(
        Collection $rows
    ): void {
        $result = $this->previewResult;

        if (! $result) {
            throw new \LogicException(
                'Nije inicijaliziran rezultat pregleda zaposlenika.'
            );
        }

        $result->beginSheet();

        $headers = $rows->get(3);

        if (! $headers) {
            $result->add(
                4,
                'file_error',
                'Nedostaje zaglavlje u četvrtom retku.'
            );

            return;
        }

        $allowedHeaders = array_merge(
            array_values(self::TEXT_FIELDS),
            array_values(self::DATE_FIELDS)
        );

        for ($i = 1; $i <= 10; $i++) {
            $allowedHeaders[] = "certifikat_{$i}_naziv";
            $allowedHeaders[] = "certifikat_{$i}_od";
            $allowedHeaders[] = "certifikat_{$i}_do";
        }

        $map = [];

        foreach ($headers as $index => $header) {
            $key = $this->normalizePreviewHeader($header);

            if (
                ! $key
                || ! in_array($key, $allowedHeaders, true)
            ) {
                continue;
            }

            if (array_key_exists($key, $map)) {
                $result->add(
                    4,
                    'file_error',
                    "Stupac '{$header}' pojavljuje se više puta."
                );

                return;
            }

            $map[$key] = $index;
        }

        if (! array_key_exists('ime_i_prezime', $map)) {
            $result->add(
                4,
                'file_error',
                'Nedostaje obvezni stupac Ime i prezime.'
            );

            return;
        }

        for ($i = 1; $i <= 10; $i++) {
            if (
                (
                    array_key_exists("certifikat_{$i}_od", $map)
                    || array_key_exists("certifikat_{$i}_do", $map)
                )
                && ! array_key_exists(
                    "certifikat_{$i}_naziv",
                    $map
                )
            ) {
                $result->add(
                    4,
                    'file_error',
                    "Nedostaje stupac Certifikat {$i} naziv."
                );

                return;
            }
        }

        for ($index = 4; $index < $rows->count(); $index++) {
            $row = $rows->get($index);

            if (
                ! $row
                || $this->previewRowIsEmpty($row)
            ) {
                continue;
            }

            $excelRow = $index + 1;
            $name = null;

            try {
                $name = $this->previewClean(
                    $this->previewValue(
                        $row,
                        $map,
                        'ime_i_prezime'
                    )
                );

                $data = $this->readEmployeeData(
                    $row,
                    $map
                );

                $identity = $this->employeeIdentity($data);

                $employee = $this->resolveEmployee(
                    $identity
                );

                $effective = $this->effectiveEmployeeData(
                    $employee,
                    $data
                );

                $this->validateEmployeeDatePairs(
                    $effective
                );

                $certificatePlan =
                    $this->planCertificates(
                        $employee,
                        $row,
                        $map
                    );

                $effectiveIdentity =
                    $this->employeeIdentity(
                        $effective
                    );

                if (
                    $this->isAcceptedDuplicate(
                        $identity,
                        $effectiveIdentity,
                        $employee
                    )
                ) {
                    $result->add(
                        $excelRow,
                        'duplicate',
                        'Isti zaposlenik već se pojavljuje u Excel datoteci.',
                        $name
                    );

                    continue;
                }

                $context = [
                    'identity' => $identity,
                    'certificates' => $certificatePlan['operations'],
                    'certificate_snapshot' => $certificatePlan['snapshot'],
                ];

                if (! $employee) {
                    $result->planCreate(
                        $data,
                        $context
                    );

                    $result->add(
                        $excelRow,
                        'new',
                        'Novi zaposlenik.',
                        $name
                    );
                } else {
                    $changes = $this->employeeChanges(
                        $employee,
                        $data
                    );

                    $certificateChanged = collect(
                        $certificatePlan['operations']
                    )->contains(
                        fn (array $operation): bool =>
                            $operation['type'] !== 'unchanged'
                    );

                    if (
                        $changes !== []
                        || $certificateChanged
                    ) {
                        $result->planUpdate(
                            (int) $employee->getKey(),
                            $changes,
                            $employee->getRawOriginal(),
                            $context
                        );

                        $result->add(
                            $excelRow,
                            'update',
                            'Zaposlenik ili njegovi certifikati imaju promjene.',
                            $name
                        );
                    } else {
                        $result->planUnchanged(
                            (int) $employee->getKey(),
                            $employee->getRawOriginal(),
                            $context
                        );

                        $result->add(
                            $excelRow,
                            'unchanged',
                            'Zaposlenik i certifikati nemaju promjena.',
                            $name
                        );
                    }
                }

                $this->rememberAcceptedEmployee(
                    $effectiveIdentity,
                    $employee
                );
            } catch (DomainException $e) {
                $result->add(
                    $excelRow,
                    'error',
                    $e->getMessage(),
                    $name
                );
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Employee fields
    |--------------------------------------------------------------------------
    */

    private function readEmployeeData(
        $row,
        array $map
    ): array {
        $data = [
            'user_id' => $this->ownerId,
        ];

        foreach (
            self::TEXT_FIELDS as $field => $header
        ) {
            $value = $this->previewClean(
                $this->previewValue(
                    $row,
                    $map,
                    $header
                )
            );

            if (
                $value !== null
                && mb_strlen($value)
                    > self::TEXT_LIMITS[$field]
            ) {
                throw new DomainException(
                    "Polje '{$header}' premašuje dopuštenu duljinu."
                );
            }

            $data[$field] = $value;
        }

        if ($data['name'] === null) {
            throw new DomainException(
                'Nedostaje ime i prezime zaposlenika.'
            );
        }

        if (
            $data['email'] !== null
            && ! filter_var(
                $data['email'],
                FILTER_VALIDATE_EMAIL
            )
        ) {
            throw new DomainException(
                'E-mail adresa zaposlenika nije ispravna.'
            );
        }

        foreach (
            self::DATE_FIELDS as $field => $header
        ) {
            $data[$field] = $this->parsePreviewDate(
                $this->previewValue(
                    $row,
                    $map,
                    $header
                ),
                $header
            );
        }

        return $data;
    }

    /*
    |--------------------------------------------------------------------------
    | Employee identity
    |--------------------------------------------------------------------------
    */

    private function employeeIdentity(
        array $data
    ): array {
        return [
            'name' => $data['name'],
            'OIB' => $data['OIB'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
        ];
    }

    public function identityQuery(
        array $identity
    ): Builder {
        $query = Employee::withTrashed()
            ->where('user_id', $this->ownerId);

        if (filled($identity['OIB'] ?? null)) {
            return $query->where(
                'OIB',
                $identity['OIB']
            );
        }

        $query->where(
            'name',
            $identity['name']
        );

        if (filled($identity['email'] ?? null)) {
            return $query->where(
                'email',
                $identity['email']
            );
        }

        if (filled($identity['phone'] ?? null)) {
            return $query->where(
                'phone',
                $identity['phone']
            );
        }

        return $query;
    }

    public function resolveEmployee(
        array $identity,
        bool $lock = false
    ): ?Employee {
        $query = $this->identityQuery($identity)
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $matches = $query->get();

        if ($matches->count() > 1) {
            throw new DomainException(
                'Pronađeno je više zaposlenika s istim identifikatorom. Potrebna je ručna provjera.'
            );
        }

        $employee = $matches->first();

        if ($employee?->trashed()) {
            throw new DomainException(
                'Isti zaposlenik postoji među arhiviranim zapisima.'
            );
        }

        if ($employee) {
            return $employee;
        }

        /*
         * Dodatna zaštita:
         * ne stvaramo automatski novog zaposlenika
         * ako postoji isto ime, ali prethodni zapis
         * nema dostatan identifikator za sigurnu
         * identifikaciju.
         */
        $potential = Employee::withTrashed()
            ->where('user_id', $this->ownerId)
            ->where('name', $identity['name'])
            ->orderBy('id');

        if ($lock) {
            $potential->lockForUpdate();
        }

        foreach ($potential->get() as $candidate) {
            $candidateIdentity = [
                'name' => $candidate->name,
                'OIB' => $candidate->OIB,
                'email' => $candidate->email,
                'phone' => $candidate->phone,
            ];

            if (
                filled($identity['OIB'])
                && filled($candidateIdentity['OIB'])
            ) {
                continue;
            }

            if (
                $this->sameEmployeeIdentity(
                    $identity,
                    $candidateIdentity
                )
                || $this->sameEmployeeIdentity(
                    $candidateIdentity,
                    $identity
                )
                || (
                    filled($identity['OIB'])
                    && blank($candidateIdentity['OIB'])
                )
            ) {
                throw new DomainException(
                    'Postoji mogući duplikat zaposlenika. Provjerite OIB, ime, e-mail i telefon.'
                );
            }
        }

        return null;
    }

    private function comparableIdentityValue(
        mixed $value
    ): ?string {
        if (blank($value)) {
            return null;
        }

        return Str::lower(
            Str::ascii(
                trim((string) $value)
            )
        );
    }

    private function sameEmployeeIdentity(
        array $first,
        array $second
    ): bool {
        $firstOib = $this->comparableIdentityValue(
            $first['OIB'] ?? null
        );

        $secondOib = $this->comparableIdentityValue(
            $second['OIB'] ?? null
        );

        if ($firstOib !== null) {
            return $secondOib !== null
                && $firstOib === $secondOib;
        }

        if (
            $this->comparableIdentityValue(
                $first['name']
            )
            !== $this->comparableIdentityValue(
                $second['name']
            )
        ) {
            return false;
        }

        $firstEmail =
            $this->comparableIdentityValue(
                $first['email'] ?? null
            );

        if ($firstEmail !== null) {
            return $firstEmail
                === $this->comparableIdentityValue(
                    $second['email'] ?? null
                );
        }

        $firstPhone =
            $this->comparableIdentityValue(
                $first['phone'] ?? null
            );

        if ($firstPhone !== null) {
            return $firstPhone
                === $this->comparableIdentityValue(
                    $second['phone'] ?? null
                );
        }

        return true;
    }

    private function isAcceptedDuplicate(
        array $identity,
        array $effectiveIdentity,
        ?Employee $employee
    ): bool {
        foreach (
            $this->acceptedEmployees as $accepted
        ) {
            if (
                $employee
                && $accepted['id'] !== null
                && (int) $employee->getKey()
                    === $accepted['id']
            ) {
                return true;
            }

            /*
            * Ako dva retka imaju isto ime, a samo
            * jedan ima OIB, nije sigurno automatski
            * stvarati oba zaposlenika.
            */
            $acceptedOib = $this->comparableIdentityValue(
                $accepted['identity']['OIB'] ?? null
            );

            $currentOib = $this->comparableIdentityValue(
                $effectiveIdentity['OIB'] ?? null
            );

            $sameName =
                $this->comparableIdentityValue(
                    $accepted['identity']['name']
                )
                === $this->comparableIdentityValue(
                    $effectiveIdentity['name']
                );

            if (
                $sameName
                && (
                    ($acceptedOib === null && $currentOib !== null)
                    || ($acceptedOib !== null && $currentOib === null)
                )
            ) {
                return true;
            }

            if (
                $this->sameEmployeeIdentity(
                    $identity,
                    $accepted['identity']
                )
                || $this->sameEmployeeIdentity(
                    $accepted['identity'],
                    $identity
                )
                || $this->sameEmployeeIdentity(
                    $effectiveIdentity,
                    $accepted['identity']
                )
                || $this->sameEmployeeIdentity(
                    $accepted['identity'],
                    $effectiveIdentity
                )
            ) {
                return true;
            }
        }

        return false;
    }

    private function rememberAcceptedEmployee(
        array $identity,
        ?Employee $employee
    ): void {
        $this->acceptedEmployees[] = [
            'id' => $employee
                ? (int) $employee->getKey()
                : null,
            'identity' => $identity,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Existing employee values and changes
    |--------------------------------------------------------------------------
    */

    private function effectiveEmployeeData(
        ?Employee $employee,
        array $data
    ): array {
        if (! $employee) {
            return $data;
        }

        $effective = $data;

        foreach ($data as $field => $value) {
            if ($field === 'user_id') {
                $effective[$field] =
                    (int) $employee->user_id;

                continue;
            }

            if ($value !== null) {
                continue;
            }

            $effective[$field] =
                $this->comparableValue(
                    $employee->getAttribute($field)
                );
        }

        return $effective;
    }

    private function employeeChanges(
        Employee $employee,
        array $data
    ): array {
        $changes = [];

        foreach ($data as $field => $value) {
            if (
                $field === 'user_id'
                || $value === null
            ) {
                continue;
            }

            $current = $this->comparableValue(
                $employee->getAttribute($field)
            );

            if ((string) $current !== (string) $value) {
                $changes[$field] = $value;
            }
        }

        return $changes;
    }

    private function comparableValue(
        mixed $value
    ): mixed {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return $value;
    }

    private function validateEmployeeDatePairs(
        array $data
    ): void {
        $pairs = [
            [
                'employeed_at',
                'contract_ended_at',
                'Datum prekida ugovora ne može biti prije datuma zaposlenja.',
            ],
            [
                'medical_examination_valid_from',
                'medical_examination_valid_until',
                'Liječnički pregled: datum isteka je prije početnog datuma.',
            ],
            [
                'toxicology_valid_from',
                'toxicology_valid_until',
                'Toksikologija: datum isteka je prije početnog datuma.',
            ],
            [
                'handling_flammable_materials_valid_from',
                'handling_flammable_materials_valid_until',
                'Rukovanje zapaljivim tvarima: datum isteka je prije početnog datuma.',
            ],
            [
                'employers_authorization_valid_from',
                'employers_authorization_valid_until',
                'Ovlaštenik poslodavca: datum isteka je prije početnog datuma.',
            ],
        ];

        foreach ($pairs as [$start, $end, $message]) {
            if (
                filled($data[$start] ?? null)
                && filled($data[$end] ?? null)
                && $data[$end] < $data[$start]
            ) {
                throw new DomainException($message);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Certificate preview
    |--------------------------------------------------------------------------
    */

    private function planCertificates(
        ?Employee $employee,
        $row,
        array $map
    ): array {
        $existing = $employee
            ? $employee->certificates()
                ->orderBy('id')
                ->get()
            : collect();

        $snapshot = $existing
            ->map(
                fn (EmployeeCertificate $certificate): array =>
                    $certificate->getRawOriginal()
            )
            ->values()
            ->all();

        $operations = [];
        $seenTitles = [];

        for ($i = 1; $i <= 10; $i++) {
            $title = $this->previewClean(
                $this->previewValue(
                    $row,
                    $map,
                    "certifikat_{$i}_naziv"
                )
            );

            $rawFrom = $this->previewValue(
                $row,
                $map,
                "certifikat_{$i}_od"
            );

            $rawUntil = $this->previewValue(
                $row,
                $map,
                "certifikat_{$i}_do"
            );

            if ($title === null) {
                if (
                    ! $this->previewValueIsEmpty($rawFrom)
                    || ! $this->previewValueIsEmpty($rawUntil)
                ) {
                    throw new DomainException(
                        "Certifikat {$i}: upisan je datum, ali nedostaje naziv."
                    );
                }

                continue;
            }

            if (mb_strlen($title) > 191) {
                throw new DomainException(
                    "Certifikat {$i}: naziv je predugačak."
                );
            }

            $normalizedTitle =
                $this->comparableIdentityValue($title);

            if (isset($seenTitles[$normalizedTitle])) {
                throw new DomainException(
                    "Certifikat '{$title}' pojavljuje se više puta kod istog zaposlenika."
                );
            }

            $seenTitles[$normalizedTitle] = true;

            $validFrom = $this->parsePreviewDate(
                $rawFrom,
                "Certifikat {$i} - vrijedi od"
            );

            $validUntil = $this->parsePreviewDate(
                $rawUntil,
                "Certifikat {$i} - vrijedi do"
            );

            $matches = $existing->filter(
                fn (EmployeeCertificate $certificate): bool =>
                    $this->comparableIdentityValue(
                        $certificate->title
                    ) === $normalizedTitle
            );

            if ($matches->count() > 1) {
                throw new DomainException(
                    "Postoji više certifikata s nazivom '{$title}'. Potrebna je ručna provjera."
                );
            }

            /** @var EmployeeCertificate|null $certificate */
            $certificate = $matches->first();

            if (! $certificate) {
                $this->validateCertificateDates(
                    $title,
                    $validFrom,
                    $validUntil
                );

                $operations[] = [
                    'type' => 'create',
                    'data' => [
                        'title' => $title,
                        'valid_from' => $validFrom,
                        'valid_until' => $validUntil,
                    ],
                ];

                continue;
            }

            /*
             * Prazna Excel ćelija ne briše
             * postojeći datum certifikata.
             */
            $oldFrom = $certificate->valid_from
                ?->format('Y-m-d');

            $oldUntil = $certificate->valid_until
                ?->format('Y-m-d');

            $effectiveFrom = $validFrom ?? $oldFrom;
            $effectiveUntil = $validUntil ?? $oldUntil;

            $this->validateCertificateDates(
                $title,
                $effectiveFrom,
                $effectiveUntil
            );

            $changes = [];

            if (
                $validFrom !== null
                && $validFrom !== $oldFrom
            ) {
                $changes['valid_from'] = $validFrom;
            }

            if (
                $validUntil !== null
                && $validUntil !== $oldUntil
            ) {
                $changes['valid_until'] = $validUntil;
            }

            $operations[] = [
                'type' => $changes === []
                    ? 'unchanged'
                    : 'update',
                'id' => (int) $certificate->getKey(),
                'data' => $changes,
                'original' => $certificate->getRawOriginal(),
            ];
        }

        return [
            'snapshot' => $snapshot,
            'operations' => $operations,
        ];
    }

    private function validateCertificateDates(
        string $title,
        ?string $validFrom,
        ?string $validUntil
    ): void {
        if (
            $validFrom !== null
            && $validUntil !== null
            && $validUntil < $validFrom
        ) {
            throw new DomainException(
                "Certifikat '{$title}': datum isteka je prije početnog datuma."
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Excel values
    |--------------------------------------------------------------------------
    */

    private function previewValue(
        $row,
        array $map,
        string $key
    ): mixed {
        return array_key_exists($key, $map)
            ? ($row[$map[$key]] ?? null)
            : null;
    }

    private function previewValueIsEmpty(
        mixed $value
    ): bool {
        return $value === null
            || (
                is_string($value)
                && trim($value) === ''
            );
    }

    private function previewRowIsEmpty(
        $row
    ): bool {
        foreach ($row as $value) {
            if (
                ! $this->previewValueIsEmpty($value)
            ) {
                return false;
            }
        }

        return true;
    }

    private function previewClean(
        mixed $value
    ): ?string {
        if ($value === null) {
            return null;
        }

        if (! is_scalar($value)) {
            throw new DomainException(
                'Pronađena je neispravna tekstualna vrijednost.'
            );
        }

        $value = trim((string) $value);

        return $value === ''
            ? null
            : $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Strict date validation
    |--------------------------------------------------------------------------
    */

    private function parsePreviewDate(
        mixed $value,
        string $label
    ): ?string {
        if ($this->previewValueIsEmpty($value)) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            $date = $value->format('Y-m-d');

            if ((int) $value->format('Y') >= 1000) {
                return $date;
            }

            throw new DomainException(
                "Neispravan datum: {$label}."
            );
        }

        if (is_numeric($value)) {
            $serial = (float) $value;

            if (
                ! is_finite($serial)
                || $serial < 1
                || $serial >= 2958466
                || (
                    Date::getExcelCalendar()
                        === Date::CALENDAR_WINDOWS_1900
                    && (int) $serial === 60
                )
            ) {
                throw new DomainException(
                    "Neispravan Excel datum: {$label}."
                );
            }

            try {
                $date = Date::excelToDateTimeObject(
                    $serial
                );

                if (
                    (int) $date->format('Y') >= 1000
                    && (int) $date->format('Y') <= 9999
                ) {
                    return $date->format('Y-m-d');
                }
            } catch (\Throwable) {
                // Prijava pogreške ispod.
            }

            throw new DomainException(
                "Neispravan Excel datum: {$label}."
            );
        }

        if (! is_string($value)) {
            throw new DomainException(
                "Neispravan datum: {$label}."
            );
        }

        $value = rtrim(
            trim($value),
            '.'
        );

        $format = null;

        if (
            preg_match(
                '~^(\d{1,2})([./-])(\d{1,2})\2(\d{2}|\d{4})$~D',
                $value,
                $matches
            )
        ) {
            $separator = $matches[2];

            $yearFormat = strlen($matches[4]) === 2
                ? 'y'
                : 'Y';

            $format = 'j'
                . $separator
                . 'n'
                . $separator
                . $yearFormat;
        } elseif (
            preg_match(
                '~^\d{4}-\d{2}-\d{2}$~D',
                $value
            )
        ) {
            $format = 'Y-m-d';
        }

        if ($format !== null) {
            try {
                $date = DateTimeImmutable::createFromFormat(
                    '!' . $format,
                    $value
                );

                $errors =
                    DateTimeImmutable::getLastErrors();

                if (
                    $date !== false
                    && (
                        $errors === false
                        || (
                            $errors['warning_count'] === 0
                            && $errors['error_count'] === 0
                        )
                    )
                    && (int) $date->format('Y') >= 1000
                    && (int) $date->format('Y') <= 9999
                ) {
                    return $date->format('Y-m-d');
                }
            } catch (\Throwable) {
                // Prijava pogreške ispod.
            }
        }

        throw new DomainException(
            "Neispravan datum u stupcu '{$label}'. Primjer ispravnog datuma: 18.12.2026."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Existing header aliases
    |--------------------------------------------------------------------------
    */

    private function normalizePreviewHeader(
        mixed $key
    ): ?string {
        if (
            $key === null
            || ! is_scalar($key)
            || trim((string) $key) === ''
        ) {
            return null;
        }

        $key = Str::of((string) $key)
            ->lower()
            ->replace(
                ['š', 'đ', 'č', 'ć', 'ž'],
                ['s', 'd', 'c', 'c', 'z']
            )
            ->replace(
                ['/', '-', '.', '(', ')'],
                ' '
            )
            ->replace("\u{00A0}", ' ')
            ->replaceMatches('/\s+/', ' ')
            ->trim()
            ->replace(' ', '_')
            ->toString();

        return match ($key) {
            'email',
            'e_mail'
                => 'email',

            'znr_od',
            'znr_polozen_od',
            'znr_osposobljen_od',
            'znr_osposobljavanje_od'
                => 'znr_od',

            'napomena',
            'napomena_lijecnika',
            'napomena_lijecnickog_pregleda'
                => 'napomena',

            default => $key,
        };
    }
}