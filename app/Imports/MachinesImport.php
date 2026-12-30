<?php

namespace App\Imports;

use App\Models\Machine;
use App\Services\ActivityLogger;
use App\Services\ExcelImport\ImportPreviewResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\ToCollection;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class MachinesImport implements ToCollection
{
    public int $created = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    public int $skipped = 0;

    protected int $ownerId;

    public function __construct(
        private ?ImportPreviewResult $preview = null
    ) {
        $user = Auth::user();

        if (
            ! $user
            || $user->isSuperAdmin()
            || ! $user->hasModulePermission(
                'machines',
                'create'
            )
        ) {
            abort(403);
        }

        $this->ownerId =
            (int) $user->ownerId();

        if ($this->ownerId <= 0) {
            abort(403);
        }
    }

    public function collection(
        Collection $rows
    ): void {
        $this->preview?->beginSheet();

        /*
         * Excel predložak:
         *
         * red 4 = zaglavlje
         * red 5 = prvi podatak
         *
         * Collection koristi zero-based index.
         */
        $headerRowIndex = 3;
        $dataStartIndex = 4;

        $headers = $rows->get(
            $headerRowIndex
        );

        if (! $headers) {
            $this->skipped++;

            $this->preview?->add(
                4,
                'file_error',
                'Nije pronađeno zaglavlje Excel tablice.'
            );

            $this->logImport();

            return;
        }

        /*
         * Mapiranje naziva stupaca.
         */
        $map = [];

        $headerError = false;

        foreach (
            $headers as $index => $header
        ) {
            $key = $this->normalizeKey(
                $header
            );

            if ($key) {
                if (
                    $this->preview !== null
                    && array_key_exists($key, $map)
                ) {
                    $this->preview->add(
                        4,
                        'file_error',
                        "Ponovljeni stupac: {$key}."
                    );

                    $headerError = true;
                }

                $map[$key] = $index;
            }
        }

        /*
         * Pregled: obavezni stupci moraju biti prisutni.
         * Izravni import zadržava postojeće ponašanje.
         */
        if ($this->preview !== null) {
            $requiredHeaders = [
                'naziv' => 'Naziv',
                'vrijedi_od' => 'Vrijedi od',
                'vrijedi_do' => 'Vrijedi do',
                'lokacija' => 'Lokacija',
            ];

            foreach ($requiredHeaders as $key => $label) {
                if (! array_key_exists($key, $map)) {
                    $this->preview->add(
                        4,
                        'file_error',
                        "Nedostaje obvezni stupac: {$label}."
                    );

                    $headerError = true;
                }
            }

            if ($headerError) {
                $this->skipped++;

                return;
            }
        }

        /*
         * Obrada redova.
         */
        for (
            $i = $dataStartIndex;
            $i < $rows->count();
            $i++
        ) {
            $row = $rows->get($i);

            if (
                ! $row
                || $this->isEmptyRow($row)
            ) {
                continue;
            }

            /*
             * Osnovni podaci.
             */
            $name = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'naziv'
                )
            );

            if (! $name) {
                $this->skipped++;

                $this->preview?->add(
                    $i + 1,
                    'error',
                    'Nedostaje naziv radne opreme.'
                );

                continue;
            }

            $manufacturer = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'proizvodac'
                )
            );

            $factoryNumber = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'tvornicki_broj'
                )
            );

            $inventoryNumber = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'inventarni_broj'
                )
            );

            $validFrom = $this->parseDate(
                $this->value(
                    $row,
                    $map,
                    'vrijedi_od'
                )
            );

            $validUntil = $this->parseDate(
                $this->value(
                    $row,
                    $map,
                    'vrijedi_do'
                )
            );

            $examinedBy = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'ispitao'
                )
            );

            $reportNo = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'broj_izvjestaja'
                )
            );

            $location = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'lokacija'
                )
            );

            $remark = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'napomena'
                )
            );

            /*
             * Obavezna polja.
             */
            if (
                ! $validFrom
                || ! $validUntil
                || ! $location
            ) {
                $this->skipped++;

                if ($this->preview !== null) {
                    $errors = [];

                    if (! $validFrom) {
                        $errors[] =
                            'Nedostaje ili nije prepoznat datum Vrijedi od.';
                    }

                    if (! $validUntil) {
                        $errors[] =
                            'Nedostaje ili nije prepoznat datum Vrijedi do.';
                    }

                    if (! $location) {
                        $errors[] =
                            'Nedostaje lokacija radne opreme.';
                    }

                    $this->preview->add(
                        $i + 1,
                        'error',
                        implode(' ', $errors),
                        $name
                    );
                }

                continue;
            }

            /*
             * Datum isteka ne smije biti prije
             * datuma ispitivanja.
             */
            if (
                Carbon::parse($validUntil)
                    ->lt(
                        Carbon::parse(
                            $validFrom
                        )
                    )
            ) {
                $this->skipped++;

                $this->preview?->add(
                    $i + 1,
                    'error',
                    'Datum isteka je prije datuma ispitivanja.',
                    $name
                );

                continue;
            }

            /*
             * Zaštita prema stvarnim duljinama
             * stupaca u bazi.
             *
             * Vrijednosti ne režemo automatski jer
             * tvornički broj, inventarni broj i broj
             * izvještaja mogu biti važni identifikatori.
             */
            if (
                mb_strlen($name) > 255
                || (
                    $manufacturer !== null
                    && mb_strlen(
                        $manufacturer
                    ) > 255
                )
                || (
                    $factoryNumber !== null
                    && mb_strlen(
                        $factoryNumber
                    ) > 125
                )
                || (
                    $inventoryNumber !== null
                    && mb_strlen(
                        $inventoryNumber
                    ) > 125
                )
                || (
                    $examinedBy !== null
                    && mb_strlen(
                        $examinedBy
                    ) > 191
                )
                || (
                    $reportNo !== null
                    && mb_strlen(
                        $reportNo
                    ) > 191
                )
                || mb_strlen(
                    $location
                ) > 255
                || (
                    $remark !== null
                    && mb_strlen(
                        $remark
                    ) > 1024
                )
            ) {
                $this->skipped++;

                $this->preview?->add(
                    $i + 1,
                    'error',
                    'Jedno ili više polja premašuje dopuštenu duljinu.',
                    $name
                );

                continue;
            }

            $userId =
                $this->ownerId;

            /*
             * Pregled: ponovljeni redovi unutar iste datoteke.
             */
            if ($this->preview !== null) {
                $identity = $this->previewIdentity(
                    $name,
                    $factoryNumber,
                    $reportNo
                );

                if (! $this->preview->claimIdentity($identity)) {
                    $this->skipped++;

                    $this->preview->add(
                        $i + 1,
                        'duplicate',
                        self::identityNumber($factoryNumber) === null
                            ? 'Zapis s istim nazivom, bez tvorničkog broja i istim brojem izvještaja već se pojavljuje u Excel datoteci.'
                            : 'Zapis s istim nazivom i tvorničkim brojem već se pojavljuje u Excel datoteci.',
                        $name
                    );

                    continue;
                }
            }

            /*
             * Postojeću radnu opremu tražimo unutar iste
             * organizacije prema nazivu i tvorničkom broju.
             * Ako tvornički broj nije zadan, razlikujemo
             * zapise i prema broju izvještaja.
             */
            $machineQuery = self::identityQuery(
                $userId,
                $name,
                $factoryNumber,
                $reportNo
            );

            /*
             * Pregled: neodređeni identitet i arhivirani zapisi.
             * Izravni uvoz zadržava postojeći upit.
             */
            if ($this->preview !== null) {
                $matches = (clone $machineQuery)
                    ->limit(2)
                    ->get();

                if ($matches->count() > 1) {
                    $this->skipped++;

                    $this->preview->add(
                        $i + 1,
                        'error',
                        'Pronađeno je više postojećih zapisa s istim identifikacijskim podacima.',
                        $name
                    );

                    continue;
                }

                $machine = $matches->first();

                if (
                    ! $machine
                    && (clone $machineQuery)
                        ->onlyTrashed()
                        ->exists()
                ) {
                    $this->skipped++;

                    $this->preview->add(
                        $i + 1,
                        'error',
                        'Isti zapis postoji među arhiviranim zapisima.',
                        $name
                    );

                    continue;
                }
            } else {
                $machine = $machineQuery->first();
            }

            /*
             * Broj izvještaja NAMJERNO nije
             * jedinstven.
             *
             * Jedan zapisnik / izvještaj može
             * obuhvatiti više komada radne opreme.
             */
            $data = [
                'user_id' =>
                    $userId,

                'name' =>
                    $name,

                'manufacturer' =>
                    $manufacturer,

                'factory_number' =>
                    $factoryNumber,

                'inventory_number' =>
                    $inventoryNumber,

                'examination_valid_from' =>
                    $validFrom,

                'examination_valid_until' =>
                    $validUntil,

                'examined_by' =>
                    $examinedBy,

                'report_number' =>
                    $reportNo,

                'location' =>
                    $location,

                'remark' =>
                    $remark,
            ];

            /*
             * Novi zapis.
             */
            if (! $machine) {
                if ($this->preview !== null) {
                    $this->preview->planCreate(
                        $data
                    );

                    $this->preview->add(
                        $i + 1,
                        'new',
                        'Novi zapis spreman za uvoz.',
                        $name
                    );
                } else {
                    Machine::create($data);
                }

                $this->created++;

                continue;
            }

            /*
             * Postojeći zapis.
             *
             * Ownership i osnovni identitet zapisa
             * ne mijenjamo tijekom importa.
             */
            $changed = [];

            foreach (
                $data as $field => $value
            ) {
                if (
                    in_array(
                        $field,
                        [
                            'user_id',
                            'name',
                            'factory_number',
                        ],
                        true
                    )
                ) {
                    continue;
                }

                /*
                 * Prazna Excel vrijednost ne briše
                 * postojeći podatak iz baze.
                 */
                if ($value === null) {
                    continue;
                }

                $current =
                    $machine->{$field};

                if (
                    $current
                    instanceof
                    \Carbon\CarbonInterface
                ) {
                    $current =
                        $current->format(
                            'Y-m-d'
                        );
                }

                if (
                    (string) (
                        $current ?? ''
                    )
                    !==
                    (string) $value
                ) {
                    $changed[$field] =
                        $value;
                }
            }

            if (empty($changed)) {
                $this->unchanged++;

                $this->preview?->add(
                    $i + 1,
                    'unchanged',
                    'Postojeći zapis nema promjena.',
                    $name
                );

                continue;
            }

            if ($this->preview !== null) {
                $this->preview->planUpdate(
                    (int) $machine->getKey(),
                    $changed,
                    $machine->getRawOriginal()
                );

                $this->preview->add(
                    $i + 1,
                    'update',
                    'Postojeći zapis ima promijenjene podatke.',
                    $name
                );
                        } else {
                            $machine->update(
                                $changed
                            );
                        }

            $this->updated++;
        }

        $this->logImport();
    }

    private static function identityNumber(
        ?string $value
    ): ?string {
        $value = trim((string) $value);

        return in_array(
            $value,
            ['', '-', '–', '—'],
            true
        )
            ? null
            : $value;
    }

    private static function whereMissingIdentityNumber(
        Builder $query,
        string $column
    ): Builder {
        return $query->where(
            function (Builder $q) use ($column): void {
                $q->whereNull($column)
                    ->orWhereIn(
                        $column,
                        ['', '-', '–', '—']
                    );
            }
        );
    }

    public static function identityQuery(
        int $ownerId,
        string $name,
        ?string $factoryNumber,
        ?string $reportNo
    ): Builder {
        $query = Machine::query()
            ->where('user_id', $ownerId)
            ->where('name', $name);

        $factoryNumber = self::identityNumber(
            $factoryNumber
        );

        /*
         * Ako je tvornički broj upisan,
         * zadržavamo postojeći identitet stroja.
         *
         * Novi broj izvještaja može se ažurirati.
         */
        if ($factoryNumber !== null) {
            return $query->where(
                'factory_number',
                $factoryNumber
            );
        }

        /*
         * Ako nema tvorničkog broja,
         * broj izvještaja razlikuje zapise.
         */
        self::whereMissingIdentityNumber(
            $query,
            'factory_number'
        );

        $reportNo = self::identityNumber(
            $reportNo
        );

        if ($reportNo !== null) {
            return $query->where(
                'report_number',
                $reportNo
            );
        }

        /*
         * Ako nedostaju oba broja, ne povezujemo
         * zapis s drugim evidentiranim izvještajem.
         */
        return self::whereMissingIdentityNumber(
            $query,
            'report_number'
        );
    }

    private function previewIdentity(
        string $name,
        ?string $factoryNumber,
        ?string $reportNo
    ): string {
        $factoryNumber = self::identityNumber(
            $factoryNumber
        );

        /*
         * Broj izvještaja je dio identiteta
         * samo kada tvornički broj nije upisan.
         */
        $reportNo = $factoryNumber === null
            ? self::identityNumber($reportNo)
            : null;

        if (
            in_array(
                DB::connection()->getDriverName(),
                ['mysql', 'mariadb'],
                true
            )
        ) {
            $keys = DB::selectOne(
                "
                SELECT
                    HEX(
                        WEIGHT_STRING(
                            CONVERT(? USING utf8mb4)
                            COLLATE utf8mb4_unicode_ci
                            AS CHAR(255)
                        )
                    ) AS name_key,
                    HEX(
                        WEIGHT_STRING(
                            CONVERT(? USING utf8mb4)
                            COLLATE utf8mb4_unicode_ci
                            AS CHAR(125)
                        )
                    ) AS factory_key,
                    HEX(
                        WEIGHT_STRING(
                            CONVERT(? USING utf8mb4)
                            COLLATE utf8mb4_unicode_ci
                            AS CHAR(191)
                        )
                    ) AS report_key
                ",
                [
                    $name,
                    $factoryNumber,
                    $reportNo,
                ]
            );

            return json_encode([
                $keys->name_key,
                $keys->factory_key,
                $keys->report_key,
            ], JSON_THROW_ON_ERROR);
        }

        return json_encode([
            $name,
            $factoryNumber,
            $reportNo,
        ], JSON_THROW_ON_ERROR);
    }

    private function logImport(): void
    {
        if ($this->preview !== null) {
            return;
        }

        ActivityLogger::import(
            module: 'Radna oprema',
            created: $this->created,
            updated: $this->updated,
            unchanged: $this->unchanged,
            skipped: $this->skipped,
        );
    }

    private function value(
        $row,
        array $map,
        string $key
    ) {
        return array_key_exists(
            $key,
            $map
        )
            ? (
                $row[
                    $map[$key]
                ]
                ?? null
            )
            : null;
    }

    private function isEmptyRow(
        $row
    ): bool {
        foreach (
            $row as $value
        ) {
            if (
                $this->clean($value)
                !== null
            ) {
                return false;
            }
        }

        return true;
    }

    private function clean(
        $value
    ): ?string {
        if ($value === null) {
            return null;
        }

        $value = trim(
            (string) $value
        );

        return $value === ''
            ? null
            : $value;
    }

    private function parseDate(
        $value
    ): ?string {
        if (
            $value === null
            || $value === ''
        ) {
            return null;
        }

        /*
         * Već parsirani datum.
         */
        if (
            $value
            instanceof
            \DateTimeInterface
        ) {
            return Carbon::instance(
                $value
            )->format(
                'Y-m-d'
            );
        }

        /*
         * Excel serijski datum.
         */
        if (is_numeric($value)) {
            try {
                return Carbon::instance(
                    Date::excelToDateTimeObject(
                        (float) $value
                    )
                )->format(
                    'Y-m-d'
                );
            } catch (\Throwable) {
                return null;
            }
        }

        $value = rtrim(
    trim(
        (string) $value
            ),
            '.'
        );

        /*
        * Stroga provjera tekstualnih datuma
        * tijekom pregleda Excel uvoza.
        *
        * Ne dopuštamo automatsko pretvaranje
        * nepostojećih datuma u druge datume.
        *
        * Izravni legacy import zadržava
        * postojeće ponašanje.
        */
        if ($this->preview !== null) {

            /*
            * ISO format: yyyy-mm-dd
            */
            if (
                preg_match(
                    '/^(\d{4})-(\d{1,2})-(\d{1,2})$/D',
                    $value,
                    $matches
                ) === 1
            ) {
                $year = (int) $matches[1];
                $month = (int) $matches[2];
                $day = (int) $matches[3];

            /*
            * Europski formati:
            *
            * dd.mm.yyyy
            * dd/mm/yyyy
            * dd-mm-yyyy
            *
            * Podržani su i dvoznamenkasti
            * dani, mjeseci i kratke godine.
            */
            } elseif (
                preg_match(
                    '/^(\d{1,2})([.\/-])(\d{1,2})\2(\d{2}|\d{4})$/D',
                    $value,
                    $matches
                ) === 1
            ) {
                $day = (int) $matches[1];
                $month = (int) $matches[3];
                $year = (int) $matches[4];

                /*
                * Pretvorba dvoznamenkaste godine.
                */
                if (strlen($matches[4]) === 2) {
                    $year += $year <= 69
                        ? 2000
                        : 1900;
                }

            } else {
                return null;
            }

            /*
            * Provjera stvarnog kalendarskog datuma
            * i raspona MariaDB DATE stupca.
            */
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

            return sprintf(
                '%04d-%02d-%02d',
                $year,
                $month,
                $day
            );
        }

        /*
        * Najčešći formati datuma
        * u Excel dokumentima.
        */
        foreach (
            [
                'd.m.Y',
                'd/m/Y',
                'd-m-Y',
                'Y-m-d',
                'd.m.y',
                'd/m/y',
                'd-m-y',
            ] as $format
        ) {
            try {
                $date =
                    Carbon::createFromFormat(
                        $format,
                        $value
                    );

                if (
                    $date !== false
                ) {
                    return $date->format(
                        'Y-m-d'
                    );
                }
            } catch (\Throwable) {
                //
            }
        }

        /*
         * Zadnji fallback.
         */
        try {
            return Carbon::parse(
                $value
            )->format(
                'Y-m-d'
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeKey(
        $key
    ): ?string {
        if (
            $key === null
            || trim(
                (string) $key
            ) === ''
        ) {
            return null;
        }

        $key = Str::of(
            (string) $key
        )
            ->lower()
            ->replace(
                [
                    'š',
                    'đ',
                    'č',
                    'ć',
                    'ž',
                ],
                [
                    's',
                    'd',
                    'c',
                    'c',
                    'z',
                ]
            )
            ->replace(
                [
                    '/',
                    '-',
                    '.',
                    '(',
                    ')',
                ],
                ' '
            )
            ->replace(
                "\u{00A0}",
                ' '
            )
            ->replaceMatches(
                '/\s+/',
                ' '
            )
            ->trim()
            ->replace(
                ' ',
                '_'
            )
            ->toString();

        return match ($key) {
            'naziv'
                => 'naziv',

            'proizvodac'
                => 'proizvodac',

            'tvornicki_broj',
            'tvorn_broj',
            'tvornicki_br',
            'tvor_broj'
                => 'tvornicki_broj',

            'inventarni_broj',
            'inventarni_br'
                => 'inventarni_broj',

            'vrijedi_od'
                => 'vrijedi_od',

            'vrijedi_do'
                => 'vrijedi_do',

            'ispitao'
                => 'ispitao',

            'broj_izvjestaja',
            'broj_izvestaja',
            'izvjestaj_broj'
                => 'broj_izvjestaja',

            'lokacija'
                => 'lokacija',

            'napomena'
                => 'napomena',

            default =>
                $key,
        };
    }
}