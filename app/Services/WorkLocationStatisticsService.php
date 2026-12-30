<?php

namespace App\Services;

use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\User;
use App\Models\WorkLocation;
use App\Support\ExpiryBadge;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class WorkLocationStatisticsService
{
    /*
    |--------------------------------------------------------------------------
    | Konfiguracija statistike lokacije
    |--------------------------------------------------------------------------
    */

    private const MODULES = [
        'employees' => [
            'label' => 'Zaposlenici',
            'deadlines' => true,
        ],

        'machines' => [
            'label' => 'Radna oprema',
            'deadlines' => true,
        ],

        'fires' => [
            'label' => 'Vatrogasni aparati',
            'deadlines' => true,
        ],

        'chemicals' => [
            'label' => 'Kemikalije',
            'deadlines' => false,
        ],

        'first_aid' => [
            'label' => 'Prva pomoć',
            'deadlines' => true,
        ],

        'miscellaneous' => [
            'label' => 'Ostala ispitivanja',
            'deadlines' => true,
        ],

        'documentation' => [
            'label' => 'Dokumentacija',
            'deadlines' => false,
        ],
    ];

    /*
    |--------------------------------------------------------------------------
    | Izračun statistike
    |--------------------------------------------------------------------------
    */

    public function calculate(
        WorkLocation $location,
        bool $includeResources = false
    ): array {
        $user = Auth::user();

        abort_unless(
            $user instanceof User
            && (
                $user->isSuperAdmin()
                || (int) $location->user_id
                    === (int) $user->ownerId()
            )
            && WorkLocationResource::canView($location),
            403
        );

        $location = WorkLocationResource::getEloquentQuery()
            ->whereKey($location->getKey())
            ->where('user_id', $location->user_id)
            ->firstOrFail();

        abort_unless(
            WorkLocationResource::canView($location),
            403
        );

        $service = app(
            WorkLocationAssignmentService::class
        );

        $rows = [];

        $allDeadlines = [];

        $totals = [
            'danger' => 0,
            'warning' => 0,
            'success' => 0,
        ];

        foreach (self::MODULES as $type => $module) {

            $definition = $service->definition($type);

            $resourceClass = $definition['resource'];

            $modelClass = $definition['model'];

            $assignmentClass = $definition['assignment'];

            $foreignKey = $definition['foreign_key'];

            /*
             * Modul bez prava pregleda ne prikazujemo
             * ni u statističkim karticama.
             */

            if (! $resourceClass::canViewAny()) {
                continue;
            }

            $table = (new $modelClass())->getTable();

            $assignedIds = $assignmentClass::query()
                ->where(
                    'work_location_id',
                    $location->getKey()
                )
                ->open()
                ->whereNotNull($foreignKey)
                ->select($foreignKey);

            $query = $resourceClass::getEloquentQuery();

            /*
             * Ne prikazujemo obrisane resurse.
             */

            if (
                in_array(
                    SoftDeletes::class,
                    class_uses_recursive($modelClass),
                    true
                )
            ) {
                $query->withoutTrashed();
            }

            /*
             * Zadržavamo postojeće pravilo aktivnih
             * matičnih zapisa s nadzorne ploče.
             */

            if (Schema::hasColumn($table, 'active')) {
                $query->where(
                    $table . '.active',
                    true
                );
            }

            $records = $query
                ->where(
                    $table . '.user_id',
                    $location->user_id
                )
                ->whereIn(
                    $table . '.id',
                    $assignedIds
                )
                ->get()
                ->filter(
                    fn (Model $record): bool =>
                        $resourceClass::canView($record)
                );

            /*
             * Učitavanje povezanih edukacija i
             * sadržaja ormarića bez N+1 upita.
             */

            if ($type === 'employees') {
                $records->load('certificates');
            }

            if ($type === 'first_aid') {
                $records->load('items');
            }

            $deadlines = [];

            $reportResources = [];

            foreach ($records as $record) {

                $name = $service->resourceLabel(
                    $record,
                    $definition
                );

                $deadlineOffset = count($deadlines);

                $this->collectDeadlines(
                    $deadlines,
                    $type,
                    $module['label'],
                    $record,
                    $name,
                    (int) $location->user_id
                );

                /*
                 * Detalje pojedinacnih resursa
                 * pripremamo samo za potrebe izvjestaja.
                 *
                 * Koristimo iste rokove koji se
                 * prikazuju u statistici lokacije.
                 */

                if ($includeResources) {

                    $reportResources[] = [

                        'name' => $name,

                        'deadlines' => array_slice(
                            $deadlines,
                            $deadlineOffset
                        ),
                    ];
                }
            }

            $counts = [
                'danger' => 0,
                'warning' => 0,
                'success' => 0,
            ];

            foreach ($deadlines as $deadline) {

                $counts[$deadline['color']]++;

                $totals[$deadline['color']]++;

                $allDeadlines[] = $deadline;
            }

            $row = [
                'type' => $type,
                'label' => $module['label'],
                'count' => $records->count(),
                'has_deadlines' => $module['deadlines'],
                'counts' => $counts,
            ];

            if ($includeResources) {

                $row['resources'] =
                    $reportResources;
            }

            $rows[] = $row;
        }

        /*
         * Rokove prikazujemo kronološki,
         * od najstarijeg prema najnovijem.
         */

        usort(
            $allDeadlines,
            fn (array $a, array $b): int =>
                strcmp(
                    $a['date_key'],
                    $b['date_key']
                )
        );

        return [
            'rows' => $rows,
            'totals' => $totals,
            'deadlines' => $allDeadlines,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Rokovi matičnih modula
    |--------------------------------------------------------------------------
    */

    protected function collectDeadlines(
        array &$deadlines,
        string $type,
        string $module,
        Model $record,
        string $name,
        int $ownerId
    ): void {
        $add = function (
            string $label,
            mixed $date
        ) use (
            &$deadlines,
            $module,
            $name
        ): void {
            $this->addDeadline(
                $deadlines,
                $module,
                $name,
                $label,
                $date
            );
        };

        switch ($type) {

            case 'employees':

                $add(
                    'Liječnički pregled',
                    $record->medical_examination_valid_until
                );

                /*
                 * ZNR - postojeća logika:
                 * 60 dana od zaposlenja ako
                 * osposobljavanje nije evidentirano.
                 */

                if (
                    blank(
                        $record->occupational_safety_valid_from
                    )
                    && filled($record->employeed_at)
                ) {
                    $add(
                        'Osposobljavanje ZNR',
                        Carbon::parse(
                            $record->employeed_at
                        )->addDays(60)
                    );
                }

                /*
                 * Zaštita od požara - rok 30 dana
                 * od zaposlenja ako nije evidentirana.
                 */
                if ($dueDate = $record->fireProtectionTrainingDueDate()) {
                    $add(
                        'Osposobljavanje iz zaštite od požara',
                        $dueDate
                    );
                }

                $columns = [

                    'toxicology_valid_until' =>
                        'Toksikologija',

                    'handling_flammable_materials_valid_until' =>
                        'Rukovanje zapaljivim tvarima',

                    'employers_authorization_valid_until' =>
                        'Ovlaštenje poslodavca',
                ];

                foreach ($columns as $column => $label) {

                    $add(
                        $label,
                        $record->getAttribute($column)
                    );
                }

                /*
                 * Dodatne edukacije i certifikati.
                 */

                foreach ($record->certificates as $certificate) {

                    if (
                        ! $this->childAvailable(
                            $certificate,
                            $ownerId
                        )
                    ) {
                        continue;
                    }

                    $attributes =
                        $certificate->getAttributes();

                    $certificateName =
                        $attributes['name']
                        ?? $attributes['title']
                        ?? $attributes['certificate_name']
                        ?? (
                            'Edukacija #'
                            . $certificate->getKey()
                        );

                    $add(
                        (string) $certificateName,
                        $certificate->valid_until
                    );
                }

                break;

            case 'machines':

                $add(
                    'Ispitivanje radne opreme',
                    $record->examination_valid_until
                );

                break;

            case 'fires':

                $add(
                    'Periodički servis',
                    $record->examination_valid_until
                );

                if (
                    filled(
                        $record->regular_examination_valid_from
                    )
                ) {
                    $add(
                        'Redovni pregled',
                        Carbon::parse(
                            $record->regular_examination_valid_from
                        )->addMonthsNoOverflow(3)
                    );
                }

                break;

            case 'first_aid':

                foreach ($record->items as $item) {

                    if (
                        ! $this->childAvailable(
                            $item,
                            $ownerId
                        )
                    ) {
                        continue;
                    }

                    $attributes = $item->getAttributes();

                    $itemName =
                        $attributes['name']
                        ?? $attributes['item_name']
                        ?? (
                            'Materijal #'
                            . $item->getKey()
                        );

                    $add(
                        (string) $itemName,
                        $item->valid_until
                    );
                }

                break;

            case 'miscellaneous':

                $add(
                    'Rok ispitivanja',
                    $record->examination_valid_until
                );

                break;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Zaštita povezanih zapisa
    |--------------------------------------------------------------------------
    */

    protected function childAvailable(
        Model $record,
        int $ownerId
    ): bool {
        $attributes = $record->getAttributes();

        if (
            array_key_exists('active', $attributes)
            && ! (bool) $attributes['active']
        ) {
            return false;
        }

        if (
            array_key_exists('deleted_at', $attributes)
            && $attributes['deleted_at'] !== null
        ) {
            return false;
        }

        if (
            array_key_exists('user_id', $attributes)
            && (int) $attributes['user_id'] !== $ownerId
        ) {
            return false;
        }

        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | Postojeći ExpiryBadge sustav rokova
    |--------------------------------------------------------------------------
    */

    protected function addDeadline(
        array &$deadlines,
        string $module,
        string $name,
        string $label,
        mixed $value
    ): void {
        if (blank($value)) {
            return;
        }

        $date = Carbon::parse($value)
            ->startOfDay();

        $color = ExpiryBadge::color($date);

        if ($color === 'gray') {
            return;
        }

        $deadlines[] = [
            'module' => $module,

            'name' => $name,

            'label' => $label,

            'date' => $date->format('d.m.Y.'),

            'date_key' => $date->format('Y-m-d'),

            'color' => $color,

            'icon' => ExpiryBadge::icon($date),

            'tooltip' => ExpiryBadge::tooltip($date),
        ];
    }
}
