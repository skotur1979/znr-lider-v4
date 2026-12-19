<?php

namespace App\Imports;

use App\Models\Fire;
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

class FiresImport implements ToCollection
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
                'fires',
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
            $key =
                $this->normalizeKey(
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

        if ($this->preview !== null) {
            $requiredHeaders = [
                'mjesto' => 'Mjesto',
                'datum_periodickog_servisa' => 'Datum periodičkog servisa',
                'vrijedi_do' => 'Vrijedi do',
                'datum_redovnog_pregleda' => 'Datum redovnog pregleda',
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

            if (
                ! array_key_exists('tvor_broj', $map)
                && ! array_key_exists('serijski_broj', $map)
            ) {
                $this->preview->add(
                    4,
                    'file_error',
                    'Nedostaje stupac tvorničkog broja ili evidencijske naljepnice.'
                );

                $headerError = true;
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
            $row =
                $rows->get($i);

            if (
                ! $row
                || $this->isEmptyRow($row)
            ) {
                continue;
            }

            $place = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'mjesto'
                )
            );

            if (! $place) {
                $this->skipped++;

                $this->preview?->add(
                    $i + 1,
                    'error',
                    'Nedostaje mjesto vatrogasnog aparata.'
                );

                continue;
            }

            $type = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'tip'
                )
            );

            $factory = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'tvor_broj'
                )
            );

            $serial = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'serijski_broj'
                )
            );

            $serviceFrom =
                $this->parseDate(
                    $this->value(
                        $row,
                        $map,
                        'datum_periodickog_servisa'
                    )
                );

            $validUntil =
                $this->parseDate(
                    $this->value(
                        $row,
                        $map,
                        'vrijedi_do'
                    )
                );

            $regularFrom =
                $this->parseDate(
                    $this->value(
                        $row,
                        $map,
                        'datum_redovnog_pregleda'
                    )
                );

            $service = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'serviser'
                )
            );

            $visible = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'uocljivost'
                )
            );

            $combined = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'uoceni_nedostaci_postupci_otklanjanja'
                )
            );

            $remark = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'uoceni_nedostaci'
                )
            );

            $action = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'postupci_otklanjanja'
                )
            );

            /*
             * Stari Excel predložak može imati
             * zajednički stupac za nedostatke
             * i postupke otklanjanja.
             */
            if (
                ! $remark
                && $combined
            ) {
                $remark = $combined;
            }

            /*
             * Obavezni podatci prema DB shemi.
             */
            if (
                ! $serviceFrom
                || ! $validUntil
                || ! $regularFrom
            ) {
                $this->skipped++;

                if ($this->preview !== null) {
                    $errors = [];

                    if (! $serviceFrom) {
                        $errors[] =
                            'Nedostaje ili je neispravan datum periodičkog servisa.';
                    }

                    if (! $validUntil) {
                        $errors[] =
                            'Nedostaje ili je neispravan datum Vrijedi do.';
                    }

                    if (! $regularFrom) {
                        $errors[] =
                            'Nedostaje ili je neispravan datum redovnog pregleda.';
                    }

                    $this->preview->add(
                        $i + 1,
                        'error',
                        implode(' ', $errors),
                        $place
                    );
                }

                continue;
            }

            /*
             * Rok periodičkog servisa ne može
             * završiti prije samog servisa.
             */
            if (
                Carbon::parse($validUntil)
                    ->lt(
                        Carbon::parse(
                            $serviceFrom
                        )
                    )
            ) {
                $this->skipped++;

                $this->preview?->add(
                    $i + 1,
                    'error',
                    'Datum isteka je prije datuma periodičkog servisa.',
                    $place
                );

                continue;
            }

            /*
             * Za siguran import potreban je barem
             * jedan stabilni identifikator aparata.
             *
             * Ne pokušavamo identificirati aparat
             * samo prema lokaciji jer se mjesto
             * aparata može promijeniti.
             */
            if (
                $factory === null
                && $serial === null
            ) {
                $this->skipped++;

                $this->preview?->add(
                    $i + 1,
                    'error',
                    'Potreban je tvornički broj ili broj evidencijske naljepnice.',
                    $place
                );

                continue;
            }

            /*
             * Duljine prema stvarnoj DB shemi:
             *
             * place                                  255
             * type                                   255
             * factory_number_year_of_production      125
             * serial_label_number                    125
             * service                                125
             * visible                                255
             * remark                                1024
             * action                                1024
             */
            if (
                mb_strlen($place) > 255
                || (
                    $type !== null
                    && mb_strlen($type) > 255
                )
                || (
                    $factory !== null
                    && mb_strlen($factory) > 125
                )
                || (
                    $serial !== null
                    && mb_strlen($serial) > 125
                )
                || (
                    $service !== null
                    && mb_strlen($service) > 125
                )
                || (
                    $visible !== null
                    && mb_strlen($visible) > 255
                )
                || (
                    $remark !== null
                    && mb_strlen($remark) > 1024
                )
                || (
                    $action !== null
                    && mb_strlen($action) > 1024
                )
            ) {
                $this->skipped++;

                $this->preview?->add(
                    $i + 1,
                    'error',
                    'Jedno ili više polja premašuje dopuštenu duljinu.',
                    $place
                );

                continue;
            }

            $userId =
                $this->ownerId;

            /*
             * Stabilni identifikatori:
             *
             * 1. tvornički broj / godina proizvodnje
             * 2. serijski broj evidencijske naljepnice
             *
             * Oba se provjeravaju samo unutar
             * organizacije trenutnog korisnika.
             */
            if ($this->preview !== null) {
                $matches = self::identityQuery(
                    $userId,
                    $factory,
                    $serial
                )
                    ->orderBy('id')
                    ->limit(2)
                    ->get();

                if ($matches->count() > 1) {
                    $this->skipped++;

                    $this->preview->add(
                        $i + 1,
                        'error',
                        'Identifikatori upućuju na više postojećih aparata.',
                        $place
                    );

                    continue;
                }

                $fire = $matches->first();

                if ($fire && $fire->trashed()) {
                    $this->skipped++;

                    $this->preview->add(
                        $i + 1,
                        'error',
                        'Isti identifikator postoji među arhiviranim zapisima.',
                        $place
                    );

                    continue;
                }

                /*
                 * Prazan identifikator pri ažuriranju ne briše
                 * stari broj. Zato provjeri oba konačna broja.
                 */
                $effectiveFactory = $factory
                    ?? $fire?->factory_number_year_of_production;

                $effectiveSerial = $serial
                    ?? $fire?->serial_label_number;

                if (
                    $fire
                    && self::identityQuery(
                        $userId,
                        $effectiveFactory,
                        $effectiveSerial
                    )
                        ->where(
                            'id',
                            '<>',
                            $fire->getKey()
                        )
                        ->exists()
                ) {
                    $this->skipped++;

                    $this->preview->add(
                        $i + 1,
                        'error',
                        'Drugi postojeći aparat ima isti identifikator.',
                        $place
                    );

                    continue;
                }

                $identities = $this->previewIdentities(
                    $effectiveFactory,
                    $effectiveSerial,
                    $fire
                );

                if (
                    ! $this->preview->claimIdentities(
                        $identities
                    )
                ) {
                    $this->skipped++;

                    $this->preview->add(
                        $i + 1,
                        'duplicate',
                        'Aparat ili jedan od njegovih identifikatora već je u Excel datoteci.',
                        $place
                    );

                    continue;
                }
            } else {
                $fireByFactory = null;

                if ($factory !== null) {
                    $fireByFactory =
                        Fire::query()
                            ->where(
                                'user_id',
                                $userId
                            )
                            ->where(
                                'factory_number_year_of_production',
                                $factory
                            )
                            ->first();
                }

                $fireBySerial = null;

                if ($serial !== null) {
                    $fireBySerial =
                        Fire::query()
                            ->where(
                                'user_id',
                                $userId
                            )
                            ->where(
                                'serial_label_number',
                                $serial
                            )
                            ->first();
                }

                /*
                 * Sigurnosna zaštita:
                 *
                 * ako tvornički broj pripada jednom
                 * aparatu, a serijski broj drugom,
                 * red ne smijemo automatski spojiti.
                 */
                if (
                    $fireByFactory
                    && $fireBySerial
                    && $fireByFactory->getKey()
                        !== $fireBySerial->getKey()
                ) {
                    $this->skipped++;

                    continue;
                }

                $fire =
                    $fireByFactory
                    ?? $fireBySerial;
            }

            $data = [
                'user_id' =>
                    $userId,

                'place' =>
                    $place,

                'type' =>
                    $type,

                'factory_number_year_of_production' =>
                    $factory,

                'serial_label_number' =>
                    $serial,

                'examination_valid_from' =>
                    $serviceFrom,

                'examination_valid_until' =>
                    $validUntil,

                'regular_examination_valid_from' =>
                    $regularFrom,

                'service' =>
                    $service,

                'visible' =>
                    $visible,

                'remark' =>
                    $remark,

                'action' =>
                    $action,
            ];

            /*
             * Novi zapis.
             */
            if (! $fire) {
                if ($this->preview !== null) {
                    $this->preview->planCreate(
                        $data
                    );

                    $this->preview->add(
                        $i + 1,
                        'new',
                        'Novi zapis spreman za uvoz.',
                        $place
                    );
                } else {
                    Fire::create($data);
                }

                $this->created++;

                continue;
            }

            /*
             * Postojeći zapis.
             *
             * user_id se nikada ne mijenja.
             *
             * Lokacija se smije promijeniti jer se
             * aparat može fizički premjestiti.
             *
             * Ako Excel polje ostane prazno, postojeća
             * vrijednost se ne briše.
             */
            $changed = [];

            foreach (
                $data as $field => $value
            ) {
                if ($field === 'user_id') {
                    continue;
                }

                if ($value === null) {
                    continue;
                }

                $current =
                    $fire->{$field};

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
                    $place
                );

                continue;
            }

            if ($this->preview !== null) {
                $this->preview->planUpdate(
                    (int) $fire->getKey(),
                    $changed,
                    $fire->getRawOriginal()
                );

                $this->preview->add(
                    $i + 1,
                    'update',
                    'Postojeći zapis ima promijenjene podatke.',
                    $place
                );
            } else {
                $fire->update(
                    $changed
                );
            }

            $this->updated++;
        }

        $this->logImport();
    }

    /*
     * Tvornički i serijski broj ne čine kombinirani ključ.
     * Svaki od njih zasebno može identificirati aparat.
     */
    public static function identityQuery(
        int $ownerId,
        ?string $factory,
        ?string $serial
    ): Builder {
        $factory = $factory === '' ? null : $factory;
        $serial = $serial === '' ? null : $serial;

        return Fire::withTrashed()
            ->where('user_id', $ownerId)
            ->where(
                function (Builder $query) use (
                    $factory,
                    $serial
                ): void {
                    if ($factory !== null) {
                        $query->where(
                            'factory_number_year_of_production',
                            $factory
                        );
                    }

                    if ($serial !== null) {
                        if ($factory !== null) {
                            $query->orWhere(
                                'serial_label_number',
                                $serial
                            );
                        } else {
                            $query->where(
                                'serial_label_number',
                                $serial
                            );
                        }
                    }

                    if (
                        $factory === null
                        && $serial === null
                    ) {
                        $query->whereRaw('1 = 0');
                    }
                }
            );
    }

    private function previewIdentities(
        ?string $factory,
        ?string $serial,
        ?Fire $fire
    ): array {
        $identities = [];

        /*
         * Rezerviraj i prethodne brojeve postojećeg aparata
         * da dva Excel retka ne mogu ažurirati isti aparat.
         */
        $values = [
            ['factory', $factory],
            ['serial', $serial],
            ['factory', $fire?->factory_number_year_of_production],
            ['serial', $fire?->serial_label_number],
        ];

        foreach ($values as [$kind, $value]) {
            if ($value === null || $value === '') {
                continue;
            }

            if (
                in_array(
                    DB::connection()->getDriverName(),
                    ['mysql', 'mariadb'],
                    true
                )
            ) {
                $key = DB::selectOne(
                    'SELECT HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4)
                        COLLATE utf8mb4_unicode_ci AS CHAR(125))) AS identity_key',
                    [$value]
                )->identity_key;
            } else {
                $key = $value;
            }

            $identities[] = json_encode(
                [$kind, $key],
                JSON_THROW_ON_ERROR
            );
        }

        if ($fire) {
            $identities[] =
                'record:' . $fire->getKey();
        }

        return array_values(
            array_unique($identities)
        );
    }

    private function logImport(): void
    {
        if ($this->preview !== null) {
            return;
        }

        ActivityLogger::import(
            module: 'Vatrogasni aparati',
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
         */
        if ($this->preview !== null) {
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

            return sprintf(
                '%04d-%02d-%02d',
                $year,
                $month,
                $day
            );
        }

        /*
         * Postojeći formati datuma za izravni import.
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

                if ($date !== false) {
                    return $date->format(
                        'Y-m-d'
                    );
                }
            } catch (\Throwable) {
                //
            }
        }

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
            'mjesto'
                => 'mjesto',

            'tip'
                => 'tip',

            'tvor_broj',
            'tvorn_broj',
            'tvornicki_broj',
            'tvornicki_broj_godina_proizvodnje',
            'tvor_broj_god_proizv',
            'tvor_broj_godina_proizvodnje'
                => 'tvor_broj',

            'serijski_broj',
            'ser_broj',
            'serijski_broj_eviden_naljepnice',
            'serijski_broj_evidencijske_naljepnice',
            'serijski_broj_evidenc_naljepnice',
            'serijski_broj_evid_naljepnice'
                => 'serijski_broj',

            'datum_periodickog_servisa'
                => 'datum_periodickog_servisa',

            'vrijedi_do'
                => 'vrijedi_do',

            'datum_redovnog_pregleda'
                => 'datum_redovnog_pregleda',

            'redovni_pregled_vrijedi_do'
                => 'redovni_pregled_vrijedi_do',

            'serviser'
                => 'serviser',

            'uocljivost'
                => 'uocljivost',

            'uoceni_nedostaci_postupci_otklanjanja',
            'uoceni_nedostatci_postupci_otklanjanja'
                => 'uoceni_nedostaci_postupci_otklanjanja',

            'uoceni_nedostaci',
            'uoceni_nedostatci'
                => 'uoceni_nedostaci',

            'postupci_otklanjanja',
            'postupak_otklanjanja'
                => 'postupci_otklanjanja',

            default =>
                $key,
        };
    }
}