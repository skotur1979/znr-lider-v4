<?php

namespace App\Imports;

use App\Models\PPEEquipment;
use App\Services\ExcelImport\ImportPreviewResult;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class PPEEquipmentPreviewImport extends PPEEquipmentImport
{
    private const HEADERS = [
        'naziv_ozo' => 'name',
        'naziv' => 'name',
        'name' => 'name',

        'hrn_en_norma' => 'standard',
        'hrn_en' => 'standard',
        'norma' => 'standard',
        'standard' => 'standard',

        'rok_uporabe' => 'duration_months',
        'rok_uporabe_mjeseci' => 'duration_months',
        'rok_mjeseci' => 'duration_months',
        'duration_months' => 'duration_months',
    ];

    public function __construct(
        int $ownerId,
        private ImportPreviewResult $previewResult
    ) {
        parent::__construct($ownerId);
    }

    /*
    |--------------------------------------------------------------------------
    | READ-ONLY PREVIEW
    |--------------------------------------------------------------------------
    */

    public function collection(
        Collection $rows
    ): void {
        $result = $this->previewResult;

        $result->beginSheet();

        /*
         * Registar OZO koristi zaglavlje
         * u prvom retku Excel datoteke.
         */
        $header = $rows->first();

        if (! $header) {
            $result->add(
                1,
                'file_error',
                'Nedostaje zaglavlje Excel datoteke.'
            );

            return;
        }

        $map = [];

        foreach ($header as $index => $column) {
            $normalized = $this->normalize(
                $column
            );

            $key = self::HEADERS[
                $normalized
            ] ?? null;

            if ($key === null) {
                continue;
            }

            /*
             * Provjera ponovljenog stupca,
             * uključujući alternativne nazive.
             */
            if (array_key_exists($key, $map)) {
                $result->add(
                    1,
                    'file_error',
                    "Stupac '{$column}' pojavljuje se više puta."
                );

                return;
            }

            $map[$key] = $index;
        }

        if (! array_key_exists('name', $map)) {
            $result->add(
                1,
                'file_error',
                'Excel mora sadržavati obvezni stupac Naziv OZO.'
            );

            return;
        }

        /*
         * Podaci počinju od drugog retka.
         */
        foreach (
            $rows->skip(1)->values()
            as $index => $row
        ) {
            if ($this->isEmptyRow($row)) {
                continue;
            }

            $excelRow = $index + 2;
            $name = null;

            try {
                /*
                 * Naziv OZO.
                 */
                $name = $this->cleanText(
                    $this->value(
                        $row,
                        $map,
                        ['name']
                    )
                );

                if (! $name) {
                    throw new DomainException(
                        'Nedostaje naziv OZO.'
                    );
                }

                if (mb_strlen($name) > 191) {
                    throw new DomainException(
                        'Naziv OZO može imati najviše 191 znak.'
                    );
                }

                /*
                 * HRN EN / Norma.
                 */
                $standard = $this->cleanText(
                    $this->value(
                        $row,
                        $map,
                        ['standard']
                    )
                );

                if (
                    $standard !== null
                    && mb_strlen($standard) > 191
                ) {
                    throw new DomainException(
                        'HRN EN / Norma može imati najviše 191 znak.'
                    );
                }

                /*
                 * Rok uporabe u mjesecima.
                 */
                $duration = $this->parseDuration(
                    $this->value(
                        $row,
                        $map,
                        ['duration_months']
                    )
                );

                /*
                 * Identitet zapisa ostaje:
                 *
                 * user_id + name
                 *
                 * Norma nije dio identiteta.
                 * Is_active nije dio identiteta.
                 */
                $matches = PPEEquipment::query()
                    ->where(
                        'user_id',
                        $this->ownerId
                    )
                    ->where(
                        'name',
                        $name
                    )
                    ->orderBy('id')
                    ->get();

                if ($matches->count() > 1) {
                    throw new DomainException(
                        'Postoji više OZO zapisa s istim nazivom unutar organizacije.'
                    );
                }

                /** @var PPEEquipment|null $record */
                $record = $matches->first();

                /*
                 * Duplikati unutar Excel datoteke.
                 *
                 * Ujednačavamo velika i mala slova,
                 * dijakritičke znakove i razmake.
                 */
                $identities = [
                    'ppe_equipment:name:'
                        . $this->ownerId
                        . ':'
                        . $this->normalizeIdentity($name),
                ];

                if ($record) {
                    $identities[] =
                        'ppe_equipment:id:'
                        . $record->getKey();
                }

                /*
                 * Identitet rezerviramo tek nakon
                 * uspješne validacije retka.
                 */
                if (
                    ! $result->claimIdentities(
                        $identities
                    )
                ) {
                    $result->add(
                        $excelRow,
                        'duplicate',
                        'OZO s ovim nazivom već se pojavljuje u Excel datoteci.',
                        $name
                    );

                    continue;
                }

                /*
                 * CREATE
                 *
                 * Novi OZO zapis je aktivan,
                 * kao i u postojećem importeru.
                 */
                if (! $record) {
                    $result->planCreate([
                        'user_id' =>
                            $this->ownerId,

                        'name' =>
                            $name,

                        'standard' =>
                            $standard,

                        'duration_months' =>
                            $duration,

                        'is_active' =>
                            true,
                    ]);

                    $result->add(
                        $excelRow,
                        'new',
                        'Novi zapis Registra OZO.',
                        $name
                    );

                    continue;
                }

                /*
                 * UPDATE
                 *
                 * Prazna Excel vrijednost
                 * ne briše postojeći podatak.
                 */
                $changed = [];

                if (
                    $standard !== null
                    && (string) (
                        $record->standard ?? ''
                    ) !== $standard
                ) {
                    $changed['standard'] =
                        $standard;
                }

                if (
                    $duration !== null
                    && (
                        $record->duration_months === null
                        || (int) $record->duration_months
                            !== $duration
                    )
                ) {
                    $changed['duration_months'] =
                        $duration;
                }

                /*
                 * Import ne mijenja:
                 *
                 * - user_id
                 * - name
                 * - is_active
                 * - attachments
                 *
                 * Deaktivirani OZO ne aktiviramo
                 * ponovnim Excel uvozom.
                 */
                if ($changed === []) {
                    $result->planUnchanged(
                        (int) $record->getKey(),
                        $record->getRawOriginal()
                    );

                    $result->add(
                        $excelRow,
                        'unchanged',
                        'Postojeći OZO zapis nema promjena.',
                        $name
                    );

                    continue;
                }

                $result->planUpdate(
                    (int) $record->getKey(),
                    $changed,
                    $record->getRawOriginal()
                );

                $message = $record->is_active
                    ? 'Postojeći OZO zapis ima promjene.'
                    : 'Postojeći deaktivirani OZO zapis ima promjene. Status deaktivacije ostaje nepromijenjen.';

                $result->add(
                    $excelRow,
                    'update',
                    $message,
                    $name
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
    | DURATION VALIDATION
    |--------------------------------------------------------------------------
    */

    private function parseDuration(
        mixed $value
    ): ?int {
        if (
            $value === null
            || (
                is_string($value)
                && trim($value) === ''
            )
        ) {
            return null;
        }

        if (! is_numeric($value)) {
            throw new DomainException(
                'Rok uporabe mora biti broj mjeseci.'
            );
        }

        $number = (float) $value;

        if (
            ! is_finite($number)
            || $number < 0
            || $number > 120
        ) {
            throw new DomainException(
                'Rok uporabe mora biti između 0 i 120 mjeseci.'
            );
        }

        /*
         * Sprječavamo automatsko odsijecanje
         * decimalnog dijela broja.
         *
         * Primjer: 2,5 mjeseca nije 2 mjeseca.
         */
        if (floor($number) !== $number) {
            throw new DomainException(
                'Rok uporabe mora biti cijeli broj mjeseci.'
            );
        }

        return (int) $number;
    }

    /*
    |--------------------------------------------------------------------------
    | DUPLICATE IDENTIFIER
    |--------------------------------------------------------------------------
    */

    private function normalizeIdentity(
        string $name
    ): string {
        $name = $this->cleanText($name) ?? '';

        $normalized = Str::ascii($name);

        return Str::lower(
            $normalized !== ''
                ? $normalized
                : $name
        );
    }
}