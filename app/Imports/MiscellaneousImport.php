<?php

namespace App\Imports;

use App\Models\Category;
use App\Models\Miscellaneous;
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

class MiscellaneousImport implements ToCollection
{
    public int $created = 0;

    public int $updated = 0;

    public int $unchanged = 0;

    public int $skipped = 0;

    protected int $ownerId;

    protected bool $canCreateCategories = false;

    public function __construct(
        private ?ImportPreviewResult $preview = null
    ) {
        $user = Auth::user();

        if (
            ! $user
            || $user->isSuperAdmin()
            || ! $user->hasModulePermission(
                'miscellaneous',
                'create'
            )
            || ! $user->hasModulePermission(
                'miscellaneous',
                'update'
            )
        ) {
            abort(403);
        }

        $this->ownerId =
            (int) $user->ownerId();

        if ($this->ownerId <= 0) {
            abort(403);
        }

        /*
         * Nova kategorija kroz import smije se
         * kreirati samo ako korisnik ima CREATE
         * pravo za modul Kategorije ispitivanja.
         */
        $this->canCreateCategories =
            $user->hasModulePermission(
                'categories',
                'create'
            );
    }

    public function collection(
        Collection $rows
    ): void {
        $this->preview?->beginSheet();

        $headerRowIndex = 3;
        $dataStartIndex = 4;

        $headers =
            $rows->get(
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

                $map[$key] =
                    $index;
            }
        }

        /*
         * Provjera strukture Excel datoteke.
         */
        if ($this->preview !== null) {
            $requiredHeaders = [
                'naziv' => 'Naziv',
                'kategorija' => 'Kategorija',
                'vrijedi_od' => 'Vrijedi od',
                'vrijedi_do' => 'Vrijedi do',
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

            $name = $this->clean(
                $this->value(
                    $row,
                    $map,
                    'naziv'
                )
            );

            $categoryName =
                $this->clean(
                    $this->value(
                        $row,
                        $map,
                        'kategorija'
                    )
                );

            $examiner =
                $this->clean(
                    $this->value(
                        $row,
                        $map,
                        'ispitao'
                    )
                );

            $reportNo =
                $this->clean(
                    $this->value(
                        $row,
                        $map,
                        'broj_izvjestaja'
                    )
                );

            $validFrom =
                $this->parseDate(
                    $this->value(
                        $row,
                        $map,
                        'vrijedi_od'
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

            $remark =
                $this->clean(
                    $this->value(
                        $row,
                        $map,
                        'napomena'
                    )
                );

            /*
             * Obavezni podaci.
             */
            if (
                ! $name
                || ! $categoryName
                || ! $validFrom
                || ! $validUntil
            ) {
                $this->skipped++;

                if ($this->preview !== null) {
                    $errors = [];

                    if (! $name) {
                        $errors[] =
                            'Nedostaje naziv ispitivanja.';
                    }

                    if (! $categoryName) {
                        $errors[] =
                            'Nedostaje kategorija ispitivanja.';
                    }

                    if (! $validFrom) {
                        $errors[] =
                            'Nedostaje ili je neispravan datum Vrijedi od.';
                    }

                    if (! $validUntil) {
                        $errors[] =
                            'Nedostaje ili je neispravan datum Vrijedi do.';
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
             * Duljine prema stvarnoj DB shemi.
             */
            if (
                mb_strlen($name) > 512
                || mb_strlen($categoryName) > 256
                || (
                    $examiner !== null
                    && mb_strlen($examiner) > 256
                )
                || (
                    $reportNo !== null
                    && mb_strlen($reportNo) > 191
                )
                || (
                    $remark !== null
                    && mb_strlen($remark) > 1024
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

            /*
             * Datum završetka ne može biti prije
             * početnog datuma valjanosti.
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

            $userId =
                $this->ownerId;

            /*
             * Kategoriju tražimo isključivo
             * unutar trenutne organizacije.
             */
            $category =
                Category::query()
                    ->where(
                        'user_id',
                        $userId
                    )
                    ->where(
                        'name',
                        $categoryName
                    )
                    ->first();

            /*
             * Ako kategorija ne postoji,
             * kreiranje zahtijeva CREATE pravo
             * za categories.
             */
            if (! $category) {
                if (
                    ! $this->canCreateCategories
                ) {
                    $this->skipped++;

                    $this->preview?->add(
                        $i + 1,
                        'error',
                        'Kategorija ne postoji, a nemate ovlast za njezino kreiranje.',
                        $name
                    );

                    continue;
                }

                /*
                 * Izvorni izravni import zadržava postojeće
                 * ponašanje. Pregled ne smije upisati kategoriju.
                 */
                if ($this->preview === null) {
                    $category =
                        Category::create([
                            'user_id' =>
                                $userId,

                            'name' =>
                                $categoryName,
                        ]);
                }
            }

            /*
             * Postojeći zapis tražimo prema nazivu,
             * kategoriji i broju izvještaja.
             * Različiti brojevi izvještaja mogu
             * predstavljati različita ispitivanja.
             */
            $resolution = $category
                ? $this->resolveExistingRecord(
                    userId: $userId,
                    categoryId:
                        (int) $category->id,
                    name: $name,
                    reportNo: $reportNo,
                    validFrom: $validFrom,
                    validUntil: $validUntil,
                )
                : [
                    'record' => null,
                    'ambiguous' => false,
                ];

            /*
             * Ako postoji više kandidata i nije
             * moguće jednoznačno odrediti zapis,
             * sigurnije je preskočiti red nego
             * ažurirati pogrešno ispitivanje.
             */
            if (
                $resolution['ambiguous']
            ) {
                $this->skipped++;

                $this->preview?->add(
                    $i + 1,
                    'error',
                    'Postoji više zapisa s istim nazivom i kategorijom. Nije moguće sigurno odrediti zapis.',
                    $name
                );

                continue;
            }

            /** @var Miscellaneous|null $record */
            $record =
                $resolution['record'];

            /*
             * Dodatne zaštite tijekom pregleda.
             */
            if ($this->preview !== null) {
                if (
                    $record
                    && $record->trashed()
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

                /*
                 * Kod postojećih zapisa identifikator je ID.
                 * Time se čuvaju legitimni postojeći zapisi
                 * istog naziva i kategorije.
                 *
                 * Kod novih zapisa rezerviramo naziv, kategoriju
                 * i broj izvještaja. Različiti brojevi izvještaja
                 * predstavljaju zasebne zapise.
                 */
                $identity = $record
                    ? 'record:' . $record->getKey()
                    : json_encode([
                        'new',

                        $category
                            ? [
                                'id',
                                (int) $category->getKey(),
                            ]
                            : [
                                'name',
                                $this->identityKey($categoryName),
                            ],

                        $this->identityKey($name),

                        self::identityReportNumber($reportNo) === null
                            ? null
                            : $this->identityKey(
                                self::identityReportNumber($reportNo)
                            ),
                    ], JSON_THROW_ON_ERROR);

                if (
                    ! $this->preview->claimIdentity(
                        $identity
                    )
                ) {
                    $this->skipped++;

                    $this->preview->add(
                        $i + 1,
                        'duplicate',
                        'Ispitivanje se već pojavljuje u Excel datoteci.',
                        $name
                    );

                    continue;
                }
            }

            $data = [
                'user_id' =>
                    $userId,

                'category_id' =>
                    $category?->id,

                'name' =>
                    $name,

                'examiner' =>
                    $examiner,

                'report_number' =>
                    $reportNo,

                'examination_valid_from' =>
                    $validFrom,

                'examination_valid_until' =>
                    $validUntil,

                'remark' =>
                    $remark,
            ];

            /*
             * Novi zapis.
             */
            if (! $record) {
                if ($this->preview !== null) {
                    $this->preview->planCreate(
                        $data,
                        [
                            'category_name' =>
                                $categoryName,
                        ]
                    );

                    $this->preview->add(
                        $i + 1,
                        'new',
                        $category
                            ? 'Novi zapis.'
                            : 'Novi zapis i nova kategorija.',
                        $name
                    );
                } else {
                    Miscellaneous::create(
                        $data
                    );
                }

                $this->created++;

                continue;
            }

            /*
             * Postojeći zapis.
             *
             * Ownership, naziv i kategoriju
             * ne mijenjamo automatskim importom.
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
                            'category_id',
                        ],
                        true
                    )
                ) {
                    continue;
                }

                /*
                 * Prazna Excel ćelija ne briše
                 * postojeću vrijednost.
                 */
                if (
                    $value === null
                    || (
                        $field === 'report_number'
                        && self::identityReportNumber($value) === null
                    )
                ) {
                    continue;
                }

                $current =
                    $record->{$field};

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
                    (int) $record->getKey(),
                    $changed,
                    $record->getRawOriginal()
                );

                $this->preview->add(
                    $i + 1,
                    'update',
                    'Postojeći zapis za ažuriranje.',
                    $name
                );
            } else {
                $record->update(
                    $changed
                );
            }

            $this->updated++;
        }

        $this->logImport();
    }

    private static function identityReportNumber(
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

    private static function baseIdentityQuery(
        int $userId,
        int $categoryId,
        string $name
    ): Builder {
        return Miscellaneous::query()
            ->where('user_id', $userId)
            ->where('category_id', $categoryId)
            ->where('name', $name);
    }

    /**
     * Zajednička provjera identiteta pri pregledu
     * i konačnom kreiranju novog zapisa.
     *
     * Broj izvještaja nije globalno jedinstven:
     * uvijek se provjerava unutar organizacije,
     * kategorije i naziva ispitivanja.
     */
    public static function identityQuery(
        int $userId,
        int $categoryId,
        string $name,
        ?string $reportNo
    ): Builder {
        $query = self::baseIdentityQuery(
            $userId,
            $categoryId,
            $name
        );

        $reportNo = self::identityReportNumber(
            $reportNo
        );

        if ($reportNo !== null) {
            return $query->whereRaw(
                'TRIM(report_number) = ?',
                [$reportNo]
            );
        }

        return $query->where(
            function (Builder $q): void {
                $q->whereNull('report_number')
                    ->orWhereIn(
                        DB::raw('TRIM(report_number)'),
                        ['', '-', '–', '—']
                    );
            }
        );
    }

    /**
     * Sigurno pronalaženje postojećeg zapisa.
     *
     * Ako je broj izvještaja upisan, ne smijemo
     * ažurirati zapis s drugim brojem izvještaja,
     * čak ni kada imaju jednake datume valjanosti.
     *
     * Ako isti identitet ima više postojećih zapisa,
     * zadržavamo postojeću provjeru datuma.
     */
    private function resolveExistingRecord(
        int $userId,
        int $categoryId,
        string $name,
        ?string $reportNo,
        string $validFrom,
        string $validUntil
    ): array {
        /*
         * U novom pregledu provjeravamo i arhivirane
         * zapise kako ih ne bismo ponovno kreirali.
         * Izravni import i dalje koristi aktivne zapise.
         */
        $query = self::identityQuery(
            $userId,
            $categoryId,
            $name,
            $reportNo
        );

        if ($this->preview !== null) {
            $query->withTrashed();
        }

        $candidates = $query->get();

        /*
         * Prazan broj izvještaja prvo traži postojeće
         * zapise bez broja. Ako takvih nema, zadržavamo
         * prethodno ponašanje za praznu Excel ćeliju:
         * postojeći zapis može se pronaći prema nazivu,
         * kategoriji i, po potrebi, datumima valjanosti.
         *
         * Postojeći broj izvještaja ne brišemo.
         * Različit UPISANI broj nikada ne koristi
         * ovaj rezervni način pronalaženja.
         */
        if (
            $candidates->isEmpty()
            && self::identityReportNumber($reportNo) === null
        ) {
            $fallback = self::baseIdentityQuery(
                $userId,
                $categoryId,
                $name
            );

            if ($this->preview !== null) {
                $fallback->withTrashed();
            }

            $candidates = $fallback->get();
        }

        if ($candidates->isEmpty()) {
            return [
                'record' => null,
                'ambiguous' => false,
            ];
        }

        if ($candidates->count() === 1) {
            return [
                'record' =>
                    $candidates->first(),

                'ambiguous' =>
                    false,
            ];
        }

        /*
         * Ako još postoji više kandidata,
         * pokušavamo potpuno podudaranje
         * datuma valjanosti.
         */
        $byDates =
            $candidates->filter(
                function (
                    Miscellaneous $record
                ) use (
                    $validFrom,
                    $validUntil
                ): bool {
                    $recordFrom =
                        $record
                            ->examination_valid_from
                            ?->format('Y-m-d');

                    $recordUntil =
                        $record
                            ->examination_valid_until
                            ?->format('Y-m-d');

                    return
                        $recordFrom
                            === $validFrom
                        &&
                        $recordUntil
                            === $validUntil;
                }
            );

        if ($byDates->count() === 1) {
            return [
                'record' =>
                    $byDates->first(),

                'ambiguous' =>
                    false,
            ];
        }

        return [
            'record' => null,
            'ambiguous' => true,
        ];
    }

    /**
     * Usklađivanje identifikatora s collationom produkcijske baze.
     *
     * SQLite koristi vlastitu usporedbu vrijednosti.
     */
    private function identityKey(
        string $value
    ): string {
        if (
            in_array(
                DB::connection()->getDriverName(),
                ['mysql', 'mariadb'],
                true
            )
        ) {
            return (string) DB::selectOne(
                'SELECT HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4)
                    COLLATE utf8mb4_unicode_ci AS CHAR(512))) AS identity_key',
                [$value]
            )->identity_key;
        }

        return $value;
    }

    private function logImport(): void
    {
        /*
         * Pregled ne smije stvarati zapise
         * u evidenciji aktivnosti.
         */
        if ($this->preview !== null) {
            return;
        }

        ActivityLogger::import(
            module: 'Ostala ispitivanja',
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

        $value =
            trim(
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
            $date = Carbon::instance(
                $value
            );

            if (
                $this->preview !== null
                && (
                    $date->year < 1000
                    || $date->year > 9999
                )
            ) {
                return null;
            }

            return $date->format(
                'Y-m-d'
            );
        }

        if (is_numeric($value)) {
            try {
                $date = Carbon::instance(
                    Date::excelToDateTimeObject(
                        (float) $value
                    )
                );

                if (
                    $this->preview !== null
                    && (
                        $date->year < 1000
                        || $date->year > 9999
                    )
                ) {
                    return null;
                }

                return $date->format(
                    'Y-m-d'
                );
            } catch (\Throwable) {
                return null;
            }
        }

        $value =
            rtrim(
                trim(
                    (string) $value
                ),
                '.'
            );

        /*
         * Stroga provjera kalendarskih datuma
         * tijekom pregleda prije uvoza.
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
         * Izvorno parsiranje datuma ostaje
         * dostupno izravnom načinu uvoza.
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

        $key =
            Str::of(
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

            'kategorija'
                => 'kategorija',

            'ispitao'
                => 'ispitao',

            'broj_izvjestaja',
            'broj_izvestaja',
            'izvjestaj_broj'
                => 'broj_izvjestaja',

            'vrijedi_od'
                => 'vrijedi_od',

            'vrijedi_do'
                => 'vrijedi_do',

            'napomena'
                => 'napomena',

            default =>
                $key,
        };
    }
}