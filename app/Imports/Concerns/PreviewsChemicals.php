<?php

namespace App\Imports\Concerns;

use App\Models\Chemical;
use App\Services\ExcelImport\ImportPreviewResult;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Shared\Date;

trait PreviewsChemicals
{
    private const CHEMICAL_PREVIEW_HEADERS = [
        'ime_proizvoda',
        'cas_broj',
        'ufi_broj',
        'piktogrami',
        'h_oznake',
        'p_oznake',
        'mjesto_upotrebe',
        'kolicina_kg_l',
        'gvi_kgvi',
        'voc',
        'stl_hzjz',
    ];

    private const CHEMICAL_FIELD_LABELS = [
        'product_name' => 'Ime proizvoda',
        'cas_number' => 'CAS broj',
        'ufi_number' => 'UFI broj',
        'usage_location' => 'Mjesto upotrebe',
        'annual_quantity' => 'Količina',
        'gvi_kgvi' => 'GVI/KGVI',
        'voc' => 'VOC',
    ];

    /**
     * Pregled bez upisivanja u bazu.
     *
     * Koriste se postojeće funkcije iz ChemicalsImport
     * za normalizaciju zaglavlja i podataka.
     */
    /**
     * Prepoznaje dodatni list s legendom
     * GHS piktograma.
     *
     * Ne preskačemo proizvoljne neispravne listove.
     * List mora imati očekivani naziv, zaglavlje
     * i svih devet GHS oznaka.
     */
    private function isChemicalLegendSheet(
        Collection $rows
    ): bool {
        if (
            strcasecmp(
                trim($this->chemicalSheetName),
                'Oznake'
            ) !== 0
        ) {
            return false;
        }

        $header = $rows->get(0);

        if (! $header) {
            return false;
        }

        if (
            $this->normalizeKey(
                $header[0] ?? null
            ) !== 'piktogram'
            || $this->normalizeKey(
                $header[1] ?? null
            ) !== 'sifra'
            || $this->normalizeKey(
                $header[2] ?? null
            ) !== 'znacenje'
        ) {
            return false;
        }

        /*
         * Očekivane oznake GHS01 do GHS09
         * nalaze se u retcima 2 do 10.
         */
        for ($index = 1; $index <= 9; $index++) {
            $row = $rows->get($index);

            if (! $row) {
                return false;
            }

            $code = strtoupper(
                trim(
                    (string) ($row[1] ?? '')
                )
            );

            if (
                $code !== sprintf(
                    'GHS%02d',
                    $index
                )
            ) {
                return false;
            }
        }

        /*
         * Dodatni neprazni stupci ili retci
         * ne smiju biti neprimjetno preskočeni.
         */
        foreach ($rows as $index => $row) {
            if ($index >= 10) {
                if (! $this->isEmptyRow($row)) {
                    return false;
                }

                continue;
            }

            foreach ($row as $column => $value) {
                if (
                    $column > 2
                    && $this->clean($value) !== null
                ) {
                    return false;
                }
            }
        }

        return true;
    }
    private function previewChemicalRows(
        Collection $rows,
        ImportPreviewResult $result
    ): void {
        $result->beginSheet();

        $headerRowIndex = 3;
        $dataStartIndex = 4;

        $headers = $rows->get($headerRowIndex);

        if (! $headers || $this->isEmptyRow($headers)) {
            $result->add(
                4,
                'file_error',
                'Nedostaje zaglavlje u četvrtom retku.'
            );

            return;
        }

        $map = [];

        foreach ($headers as $index => $header) {
            $key = $this->normalizeKey($header);

            if (
                ! $key
                || ! in_array(
                    $key,
                    self::CHEMICAL_PREVIEW_HEADERS,
                    true
                )
            ) {
                continue;
            }

            if (array_key_exists($key, $map)) {
                $result->add(
                    4,
                    'file_error',
                    "Stupac {$header} pojavljuje se više puta."
                );

                return;
            }

            $map[$key] = $index;
        }

        if (! array_key_exists('ime_proizvoda', $map)) {
            $result->add(
                4,
                'file_error',
                'Nedostaje obvezni stupac Ime proizvoda.'
            );

            return;
        }

        for (
            $i = $dataStartIndex;
            $i < $rows->count();
            $i++
        ) {
            $row = $rows->get($i);

            if (! $row || $this->isEmptyRow($row)) {
                continue;
            }

            $this->previewChemicalRow(
                $row,
                $map,
                $i + 1,
                $result
            );
        }
    }

    private function previewChemicalRow(
        $row,
        array $map,
        int $rowNumber,
        ImportPreviewResult $result
    ): void {
        $productName = $this->clean(
            $this->value(
                $row,
                $map,
                'ime_proizvoda'
            )
        );

        if (! $productName) {
            $result->add(
                $rowNumber,
                'error',
                'Nedostaje ime proizvoda.'
            );

            return;
        }

        $cas = $this->clean(
            $this->value(
                $row,
                $map,
                'cas_broj'
            )
        );

        $ufiRaw = $this->clean(
            $this->value(
                $row,
                $map,
                'ufi_broj'
            )
        );

        $ufi = in_array(
            $ufiRaw,
            [null, '', '/', '-'],
            true
        )
            ? null
            : $ufiRaw;

        $usageLocation = $this->clean(
            $this->value(
                $row,
                $map,
                'mjesto_upotrebe'
            )
        );

        $pictogramsRaw = $this->value(
            $row,
            $map,
            'piktogrami'
        );

        $hRaw = $this->value(
            $row,
            $map,
            'h_oznake'
        );

        $pRaw = $this->value(
            $row,
            $map,
            'p_oznake'
        );

        $dateRaw = $this->value(
            $row,
            $map,
            'stl_hzjz'
        );

        /*
         * Prazna polja i oznake bez vrijednosti
         * ne predstavljaju zahtjev za brisanje.
         */
        $dateText = $this->clean($dateRaw);

        $stlDate = null;

        if (
            ! in_array(
                $dateText,
                [null, '', '/', '-'],
                true
            )
        ) {
            $stlDate = $this->parseChemicalPreviewDate(
                $dateRaw
            );

            if ($stlDate === null) {
                $result->add(
                    $rowNumber,
                    'error',
                    'Neispravan datum STL/HZJZ.',
                    $productName
                );

                return;
            }
        }

        /*
         * Provjera unesenih kodova prije upotrebe
         * postojećih funkcija za njihovu obradu.
         */
        foreach ([
            'GHS' => $pictogramsRaw,
            'H' => $hRaw,
            'P' => $pRaw,
        ] as $type => $raw) {
            $invalidCode = $this
                ->findInvalidChemicalPreviewCode(
                    $raw,
                    $type
                );

            if ($invalidCode !== null) {
                $result->add(
                    $rowNumber,
                    'error',
                    "Neprepoznata ili nepotpuna {$type} oznaka: "
                        . $invalidCode,
                    $productName
                );

                return;
            }
        }

        /*
         * Koristimo postojeće funkcije.
         * Ne uvodimo nove mape H i P oznaka.
         */
                $hazardPictograms = $this->parsePictograms(
            $pictogramsRaw
        );

        /*
         * Ako Excel sadrži umetnute slike
         * u stupcu Piktogrami, moraju biti
         * navedene i odgovarajuće tekstualne
         * GHS oznake.
         *
         * Slike ne klasificiramo automatski.
         */
        if (array_key_exists('piktogrami', $map)) {
            $coordinate =
                \PhpOffice\PhpSpreadsheet\Cell\Coordinate
                    ::stringFromColumnIndex(
                        (int) $map['piktogrami'] + 1
                    )
                . $rowNumber;

            $drawingCount =
                $this->chemicalDrawingCoordinates[
                    $coordinate
                ] ?? 0;

            $pictogramCount = count(
                $hazardPictograms ?? []
            );

            if (
                $drawingCount > 0
                && $pictogramCount < $drawingCount
            ) {
                $result->add(
                    $rowNumber,
                    'error',
                    'U stupcu Piktogrami nalaze se '
                        . 'umetnute slike bez dovoljnog '
                        . 'broja tekstualnih GHS oznaka. '
                        . 'Upišite pripadajuće oznake, '
                        . 'npr. GHS02; GHS07.',
                    $productName
                );

                return;
            }
        }

        $hStatements = $this->parseStatementList(
            $hRaw,
            'H'
        );

        $pStatements = $this->parseStatementList(
            $pRaw,
            'P'
        );

        $data = [
            'user_id' => $this->ownerId,

            'product_name' => $productName,

            'cas_number' => $cas,

            'ufi_number' => $ufi,

            'hazard_pictograms' => $hazardPictograms,

            'h_statements' => $hStatements,

            'p_statements' => $pStatements,

            'usage_location' => $usageLocation,

            'annual_quantity' => $this->clean(
                $this->value(
                    $row,
                    $map,
                    'kolicina_kg_l'
                )
            ),

            'gvi_kgvi' => $this->clean(
                $this->value(
                    $row,
                    $map,
                    'gvi_kgvi'
                )
            ),

            'voc' => $this->clean(
                $this->value(
                    $row,
                    $map,
                    'voc'
                )
            ),

            'stl_hzjz' => $stlDate,
        ];

        /*
         * Provjera stvarnih ograničenja baze.
         */
        foreach (self::STRING_LIMITS as $field => $limit) {
            $value = $data[$field] ?? null;

            if (
                $value !== null
                && mb_strlen((string) $value) > $limit
            ) {
                $label = self::CHEMICAL_FIELD_LABELS[$field]
                    ?? $field;

                $result->add(
                    $rowNumber,
                    'error',
                    "{$label} smije sadržavati najviše "
                        . "{$limit} znakova.",
                    $productName
                );

                return;
            }
        }

        /*
         * TEXT stupci u MariaDB imaju ograničenje
         * od 65.535 bajtova.
         */
        foreach (['h_statements', 'p_statements'] as $field) {
            if ($data[$field] === null) {
                continue;
            }

            $encoded = json_encode(
                $data[$field],
                JSON_UNESCAPED_UNICODE
            );

            if (
                $encoded === false
                || strlen($encoded) > 65535
            ) {
                $result->add(
                    $rowNumber,
                    'error',
                    'Popis oznaka prelazi dopuštenu duljinu.',
                    $productName
                );

                return;
            }
        }

        /*
         * Pronalazimo sve zapise iste organizacije
         * s istim nazivom i normaliziranim CAS brojem.
         */
        $matches = $this->previewChemicalMatches(
            $productName,
            $cas
        );

        $active = $matches
            ->filter(
                fn (Chemical $chemical): bool =>
                    ! $chemical->trashed()
            )
            ->values();

        /*
         * Više aktivnih zapisa predstavlja
         * nejednoznačan identitet.
         *
         * Ne ažuriramo nasumično prvi zapis.
         */
        if ($active->count() > 1) {
            $result->add(
                $rowNumber,
                'error',
                'Postoji više aktivnih zapisa s istim '
                    . 'imenom proizvoda i CAS brojem.',
                $productName
            );

            return;
        }

        $chemical = $active->first();

        /*
         * Zadržavamo postojeće pravilo:
         * aktivni zapis ima prednost.
         *
         * Ako postoji isključivo deaktivirani zapis,
         * import ga ne vraća i ne stvara duplikat.
         */
        if (! $chemical && $matches->isNotEmpty()) {
            $result->add(
                $rowNumber,
                'error',
                'Isti proizvod postoji među '
                    . 'deaktiviranim zapisima.',
                $productName
            );

            return;
        }

        /*
         * NOVI ZAPIS.
         */
        if (! $chemical) {
            if (blank($usageLocation)) {
                $result->add(
                    $rowNumber,
                    'error',
                    'Nedostaje mjesto upotrebe kemikalije.',
                    $productName
                );

                return;
            }

            $identity = 'chemical:new:'
                . hash(
                    'sha256',
                    serialize([
                        mb_strtolower(trim($productName)),
                        $this->normalizeCas($cas),
                    ])
                );

            if (! $result->claimIdentity($identity)) {
                $result->add(
                    $rowNumber,
                    'duplicate',
                    'Isti naziv proizvoda i CAS broj '
                        . 'već postoje u Excel datoteci.',
                    $productName
                );

                return;
            }

            $data['hazard_pictograms'] =
                $hazardPictograms ?? [];

            $data['h_statements'] =
                $hStatements ?? [];

            $data['p_statements'] =
                $pStatements ?? [];

            $result->planCreate($data);

            $result->add(
                $rowNumber,
                'new',
                'Novi zapis.',
                $productName
            );

            return;
        }

        /*
         * POSTOJEĆI ZAPIS.
         *
         * Isti postojeći zapis može se obraditi
         * samo jednom unutar jedne Excel datoteke.
         */
        $identity = 'chemical:existing:'
            . $chemical->getKey();

        if (! $result->claimIdentity($identity)) {
            $result->add(
                $rowNumber,
                'duplicate',
                'Isti postojeći zapis pojavljuje se '
                    . 'više puta u Excel datoteci.',
                $productName
            );

            return;
        }

        $changed = [];

        foreach ($data as $field => $value) {
            /*
             * Vlasništvo i identifikacijska polja
             * ne mijenjamo kroz import.
             */
            if (
                in_array(
                    $field,
                    [
                        'user_id',
                        'product_name',
                        'cas_number',
                    ],
                    true
                )
            ) {
                continue;
            }

            /*
             * Prazna ćelija ne briše postojeći podatak.
             */
            if ($value === null) {
                continue;
            }

            $current = $chemical->{$field};

            if ($current instanceof DateTimeInterface) {
                $current = $current->format('Y-m-d');
            }

            if (is_array($current)) {
                $current = json_encode(
                    array_values($current),
                    JSON_UNESCAPED_UNICODE
                );
            }

            $compareValue = is_array($value)
                ? json_encode(
                    array_values($value),
                    JSON_UNESCAPED_UNICODE
                )
                : (string) $value;

            if (
                (string) ($current ?? '')
                !== (string) $compareValue
            ) {
                $changed[$field] = $value;
            }
        }

        if ($changed === []) {
            $result->add(
                $rowNumber,
                'unchanged',
                'Postojeći zapis bez promjena.',
                $productName
            );

            return;
        }

        $result->planUpdate(
            (int) $chemical->getKey(),
            $changed,
            $chemical->getRawOriginal()
        );

        $result->add(
            $rowNumber,
            'update',
            'Postojeći zapis za ažuriranje.',
            $productName
        );
    }

    /**
     * Pronalazak identičnih zapisa.
     *
     * Pripadnost organizaciji obvezna je i
     * ne preuzima se iz Excel datoteke.
     *
     * Metodu koristi i centralni servis tijekom
     * završne provjere prije spremanja.
     */
    public function previewChemicalMatches(
        string $productName,
        ?string $cas,
        bool $lock = false
    ): Collection {
        $query = Chemical::withTrashed()
            ->where(
                'user_id',
                $this->ownerId
            )
            ->whereRaw(
                'LOWER(TRIM(product_name)) = LOWER(?)',
                [
                    trim($productName),
                ]
            )
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $normalizedCas = $this->normalizeCas($cas);

        return $query
            ->get()
            ->filter(
                fn (Chemical $chemical): bool =>
                    $this->normalizeCas(
                        $chemical->cas_number
                    ) === $normalizedCas
            )
            ->values();
    }

    /**
     * Stroga provjera datuma samo za novi pregled.
     *
     * Izvorni parseDate() ostaje nepromijenjen
     * zbog kompatibilnosti direktnog importa.
     */
    private function parseChemicalPreviewDate(
        $value
    ): ?string {
        if ($value instanceof DateTimeInterface) {
            $year = (int) $value->format('Y');

            return $year >= 1 && $year <= 9999
                ? $value->format('Y-m-d')
                : null;
        }

        /*
        * Excel serijski datum.
        */
        if (is_numeric($value)) {
            $serial = (float) $value;

            if (
                ! is_finite($serial)
                || $serial < 1
                || $serial > 2958465
            ) {
                return null;
            }

            /*
            * Excelov serijski datum 60 u kalendaru
            * 1900 predstavlja nepostojeći datum.
            */
            if (
                Date::getExcelCalendar()
                    === Date::CALENDAR_WINDOWS_1900
                && (int) $serial === 60
            ) {
                return null;
            }

            try {
                $date = Date::excelToDateTimeObject(
                    $serial
                );

                $year = (int) $date->format('Y');

                return $year >= 1 && $year <= 9999
                    ? $date->format('Y-m-d')
                    : null;
            } catch (\Throwable) {
                return null;
            }
        }

        $value = $this->clean($value);

        if ($value === null) {
            return null;
        }

        $value = rtrim($value, '.');

        /*
        * Format određujemo prije pretvaranja datuma.
        *
        * Time sprječavamo interpretaciju godine
        * 26 kao godine 0026.
        */
        if (
            preg_match(
                '/^(\d{1,2})([.\/-])(\d{1,2})\2(\d{2}|\d{4})$/',
                $value,
                $matches
            )
        ) {
            $yearFormat = strlen($matches[4]) === 2
                ? 'y'
                : 'Y';

            $format = match ($matches[2]) {
                '.' => 'd.m.' . $yearFormat,
                '/' => 'd/m/' . $yearFormat,
                '-' => 'd-m-' . $yearFormat,
            };
        } elseif (
            preg_match(
                '/^\d{4}-\d{1,2}-\d{1,2}$/',
                $value
            )
        ) {
            $format = 'Y-m-d';
        } else {
            return null;
        }

        /*
        * Stroga provjera kalendarskog datuma.
        *
        * Ne dopuštamo automatsko pretvaranje
        * nepostojećih datuma u druge datume.
        */
        try {
            $date = DateTimeImmutable::createFromFormat(
                '!' . $format,
                $value
            );

            $errors = DateTimeImmutable::getLastErrors();

            if ($date === false) {
                return null;
            }

            if (
                $errors !== false
                && (
                    $errors['warning_count'] > 0
                    || $errors['error_count'] > 0
                )
            ) {
                return null;
            }

            $year = (int) $date->format('Y');

            if ($year < 1 || $year > 9999) {
                return null;
            }

            return $date->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Provjera nepodržanih oznaka.
     *
     * Koristi postojeći parser radi očuvanja
     * svih postojećih aliasa i kombinacija.
     *
     * Neispravan red se ne sprema djelomično.
     */
    /**
     * Provjera nepodržanih oznaka.
     *
     * Koristi postojeći parser radi očuvanja
     * svih postojećih aliasa i kombinacija.
     *
     * Neispravan red se ne sprema djelomično.
     */
    private function findInvalidChemicalPreviewCode(
        $value,
        string $type
    ): ?string {
        $value = $this->clean($value);

        if (
            in_array(
                $value,
                [null, '', '/', '-'],
                true
            )
        ) {
            return null;
        }

        /*
         * GHS piktogrami zadržavaju postojeće
         * separatore.
         *
         * H i P oznake koriste zajedničku
         * normalizaciju kao i stvarni parser.
         */
        $tokens = $type === 'GHS'
            ? (
                preg_split(
                    '/[,\n\r;:]+/',
                    $value
                ) ?: []
            )
            : $this->chemicalStatementTokens(
                $value
            );

        foreach ($tokens as $token) {
            $token = trim($token);

            if ($token === '') {
                continue;
            }

            if ($type === 'GHS') {
                if (
                    $this->parsePictograms(
                        $token
                    ) === null
                ) {
                    return $token;
                }

                continue;
            }

            $parsed = $this->parseStatementList(
                $token,
                $type
            );

            if (
                $parsed === null
                || $parsed === []
            ) {
                return $token;
            }

            $normalized = strtoupper(
                str_replace(
                    [' ', '_', '–', '—'],
                    ['', '', '-', '-'],
                    $token
                )
            );

            /*
             * Kod H oznaka zapisanih kao raspon
             * obje oznake moraju biti prepoznate.
             */
            if (
                $type === 'H'
                && preg_match(
                    '/^(H\d{3}[A-Z]?)-H?(\d{3}[A-Z]?)$/',
                    $normalized,
                    $matches
                )
            ) {
                if (
                    $this->parseStatementList(
                        $matches[1],
                        'H'
                    ) === null
                    || $this->parseStatementList(
                        'H' . $matches[2],
                        'H'
                    ) === null
                ) {
                    return $token;
                }
            }

            /*
             * P kombinacije ne smiju izgubiti
             * nepoznatu pojedinačnu komponentu.
             */
            if ($type === 'P') {
                $normalized = str_replace(
                    '-',
                    '',
                    $normalized
                );

                if (
                    preg_match(
                        '/^P\d{3}(?:\+\d{3})+$/',
                        $normalized
                    )
                ) {
                    $normalized = preg_replace(
                        '/\+(\d{3})/',
                        '+P$1',
                        $normalized
                    ) ?? $normalized;
                }

                if (
                    str_contains(
                        $normalized,
                        '+'
                    )
                ) {
                    $expected = explode(
                        '+',
                        $normalized
                    );

                    $actual = explode(
                        '+',
                        strtoupper(
                            implode(
                                '+',
                                $parsed
                            )
                        )
                    );

                    if (
                        array_diff(
                            $expected,
                            $actual
                        ) !== []
                    ) {
                        return $token;
                    }
                }
            }
        }

        return null;
    }
}