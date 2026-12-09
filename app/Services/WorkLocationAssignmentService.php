<?php

namespace App\Services;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Machines\MachineResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\Employee;
use App\Models\Machine;
use App\Models\User;
use App\Models\WorkLocation;
use App\Models\WorkLocationEmployee;
use App\Models\WorkLocationMachine;
use App\Filament\Resources\Fires\FireResource;
use App\Filament\Resources\Chemicals\ChemicalResource;
use App\Filament\Resources\FirstAidKits\FirstAidKitResource;
use App\Filament\Resources\Miscellaneouses\MiscellaneousResource;
use App\Filament\Resources\DocumentationItems\DocumentationItemResource;
use App\Models\Fire;
use App\Models\Chemical;
use App\Models\FirstAidKit;
use App\Models\Miscellaneous;
use App\Models\DocumentationItem;
use App\Models\WorkLocationFire;
use App\Models\WorkLocationChemical;
use App\Models\WorkLocationFirstAidKit;
use App\Models\WorkLocationMiscellaneous;
use App\Models\WorkLocationDocumentationItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WorkLocationAssignmentService
{
    public const EMPLOYEES = 'employees';

    public const MACHINES = 'machines';

    public const FIRES = 'fires';

    public const CHEMICALS = 'chemicals';

    public const FIRST_AID = 'first_aid';

    public const MISCELLANEOUS = 'miscellaneous';

    public const DOCUMENTATION = 'documentation';

    public function types(): array
    {
        return [
            self::EMPLOYEES,
            self::MACHINES,
            self::FIRES,
            self::CHEMICALS,
            self::FIRST_AID,
            self::MISCELLANEOUS,
            self::DOCUMENTATION,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Konfiguracija povezanih modula
    |--------------------------------------------------------------------------
    */

    public function definition(string $type): array
    {
        return match ($type) {

            self::EMPLOYEES => [
                'model' => Employee::class,
                'resource' => EmployeeResource::class,
                'assignment' => WorkLocationEmployee::class,
                'foreign_key' => 'employee_id',
                'snapshot_key' => 'employee_id_snapshot',
                'name_key' => 'employee_name',
                'single_location' => false,
            ],

            self::MACHINES => [
                'model' => Machine::class,
                'resource' => MachineResource::class,
                'assignment' => WorkLocationMachine::class,
                'foreign_key' => 'machine_id',
                'snapshot_key' => 'machine_id_snapshot',
                'name_key' => 'machine_name',
                'single_location' => true,
            ],


            self::FIRES => $this->additionalDefinition(
                Fire::class,
                FireResource::class,
                WorkLocationFire::class,
                'type',
                true
            ),

            self::CHEMICALS => $this->additionalDefinition(
                Chemical::class,
                ChemicalResource::class,
                WorkLocationChemical::class,
                'product_name',
                false
            ),

            self::FIRST_AID => $this->additionalDefinition(
                FirstAidKit::class,
                FirstAidKitResource::class,
                WorkLocationFirstAidKit::class,
                'location',
                true
            ),

            self::MISCELLANEOUS => $this->additionalDefinition(
                Miscellaneous::class,
                MiscellaneousResource::class,
                WorkLocationMiscellaneous::class,
                'name',
                false
            ),

            self::DOCUMENTATION => $this->additionalDefinition(
                DocumentationItem::class,
                DocumentationItemResource::class,
                WorkLocationDocumentationItem::class,
                'naziv',
                false
            ),

            default => throw new \InvalidArgumentException(
                'Nepodržana vrsta resursa lokacije.'
            ),
        };
    }


    /*
    |--------------------------------------------------------------------------
    | Zajednička konfiguracija dodatnih modula
    |--------------------------------------------------------------------------
    */

    protected function additionalDefinition(
        string $modelClass,
        string $resourceClass,
        string $assignmentClass,
        string $titleColumn,
        bool $singleLocation
    ): array {
        return [
            'model' => $modelClass,
            'resource' => $resourceClass,
            'assignment' => $assignmentClass,
            'foreign_key' => 'resource_id',
            'snapshot_key' => 'resource_id_snapshot',
            'name_key' => 'resource_name',
            'source_relation' => 'resource',
            'title_column' => $titleColumn,
            'single_location' => $singleLocation,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Naziv resursa za prikaz i povijest dodjela
    |--------------------------------------------------------------------------
    */

    public function resourceLabel(
        Model $resource,
        array $definition
    ): string {
        /*
         * Zadržavamo postojeći način imenovanja
         * zaposlenika i radne opreme.
         */

        if (! isset($definition['title_column'])) {
            return (string) $resource->name;
        }

        /*
         * Vatrogasni aparat nema zasebno polje name.
         * Koristimo tip, serijski broj i mjesto.
         */

        if ($resource instanceof Fire) {

            $parts = [
                trim((string) $resource->type),

                filled($resource->serial_label_number)
                    ? 'Br. '
                        . $resource->serial_label_number
                    : '',

                trim((string) $resource->place),
            ];

            $name = implode(
                ' — ',
                array_filter(
                    $parts,
                    static fn (string $part): bool =>
                        $part !== ''
                )
            );

        } else {

            $name = trim(
                (string) $resource->getAttribute(
                    $definition['title_column']
                )
            );
        }

        if ($name === '') {
            $name = 'Zapis #' . $resource->getKey();
        }

        return mb_substr($name, 0, 255);
    }

    /*
    |--------------------------------------------------------------------------
    | Dodjela jednog ili više resursa
    |--------------------------------------------------------------------------
    */

    public function assign(
        WorkLocation $record,
        string $type,
        array $resourceIds,
        ?string $notes = null
    ): int {
        $definition = $this->definition($type);

        $data = Validator::make(
            [
                'resources' => $resourceIds,
                'notes' => $notes,
            ],
            [
                'resources' => [
                    'required',
                    'array',
                    'min:1',
                    'max:200',
                ],
                'resources.*' => [
                    'required',
                    'integer',
                    'min:1',
                    'distinct',
                ],
                'notes' => [
                    'nullable',
                    'string',
                    'max:2000',
                ],
            ]
        )->validate();

        $resourceIds = array_map(
            'intval',
            $data['resources']
        );

        sort($resourceIds);

        return DB::transaction(
            function () use (
                $record,
                $definition,
                $resourceIds,
                $notes
            ): int {

                $location = $this->lockLocation($record);

                $this->ensureAvailable($location);

                $assignmentClass =
                    $definition['assignment'];

                $foreignKey =
                    $definition['foreign_key'];

                $assigned = 0;

                foreach ($resourceIds as $resourceId) {

                    $resource = $this->lockResource(
                        $definition,
                        $location,
                        $resourceId
                    );

                    /*
                     * Zaposlenik:
                     * samo jedna otvorena dodjela
                     * na istoj lokaciji.
                     *
                     * Oprema:
                     * samo jedna otvorena dodjela
                     * na svim lokacijama.
                     */

                    $query = $assignmentClass::query()
                        ->where(
                            $foreignKey,
                            $resource->getKey()
                        )
                        ->open();

                    if (! $definition['single_location']) {
                        $query->where(
                            'work_location_id',
                            $location->getKey()
                        );
                    }

                    $existing = $query
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {

                    $message =
                        (int) $existing->work_location_id
                            === (int) $location->getKey()

                        ? 'Odabrani resurs već je dodijeljen ovoj lokaciji.'

                        : (
                            $definition['model'] === Machine::class

                                ? 'Radna oprema već je dodijeljena drugoj lokaciji. Koristite akciju premještanja.'

                                : 'Odabrani resurs već je dodijeljen drugoj lokaciji. Koristite akciju premještanja.'
                        );

                        throw ValidationException::withMessages([
                            'resources' => $message,
                        ]);
                    }

                    $this->createAssignment(
                        $definition,
                        $location,
                        $resource,
                        $notes
                    );

                    $assigned++;
                }

                return $assigned;
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Razduživanje resursa
    |--------------------------------------------------------------------------
    */

    public function release(
        WorkLocation $record,
        string $type,
        int $assignmentId
    ): void {
        $definition = $this->definition($type);

        DB::transaction(
            function () use (
                $record,
                $definition,
                $assignmentId
            ): void {

                $location = $this->lockLocation($record);

                $assignmentClass =
                    $definition['assignment'];

                $foreignKey =
                    $definition['foreign_key'];

                $assignment =
                    $assignmentClass::query()
                        ->whereKey($assignmentId)
                        ->where(
                            'work_location_id',
                            $location->getKey()
                        )
                        ->open()
                        ->lockForUpdate()
                        ->firstOrFail();

                /*
                 * Korisnik mora imati pravo uređivanja
                 * i povezanog matičnog resursa.
                 */

                $this->lockResource(
                    $definition,
                    $location,
                    (int) $assignment->{$foreignKey}
                );

                $this->endAssignment(
                    $assignment,
                    'released'
                );
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Premještanje radne opreme
    |--------------------------------------------------------------------------
    */


    public function transferMachine(
        WorkLocation $destination,
        int $machineId,
        int $expectedAssignmentId,
        ?string $notes = null
    ): void {
        $this->transferResource(
            $destination,
            self::MACHINES,
            $machineId,
            $expectedAssignmentId,
            $notes
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Zajedničko premještanje fizičkih resursa
    |--------------------------------------------------------------------------
    */

    public function transferResource(
        WorkLocation $destination,
        string $type,
        int $resourceId,
        int $expectedAssignmentId,
        ?string $notes = null
    ): void {
        Validator::make(
            ['notes' => $notes],
            [
                'notes' => [
                    'nullable',
                    'string',
                    'max:2000',
                ],
            ]
        )->validate();

        $definition = $this->definition($type);

        /*
         * Premještanje je dopušteno samo za resurse
         * koji imaju jednu aktivnu lokaciju.
         */

        if (! $definition['single_location']) {
            throw ValidationException::withMessages([
                'resources' =>
                    'Za odabrani modul koristite dodjelu ili razduživanje lokacije.',
            ]);
        }

        DB::transaction(
            function () use (
                $destination,
                $resourceId,
                $expectedAssignmentId,
                $notes,
                $definition
            ): void {

                $target = $this->lockLocation(
                    $destination
                );

                $this->ensureAvailable($target);

                $resource = $this->lockResource(
                    $definition,
                    $target,
                    $resourceId
                );

                $assignmentClass =
                    $definition['assignment'];

                $foreignKey =
                    $definition['foreign_key'];

                $current =
                    $assignmentClass::query()
                        ->where(
                            $foreignKey,
                            $resource->getKey()
                        )
                        ->open()
                        ->lockForUpdate()
                        ->first();

                /*
                 * Provjera da se dodjela nije promijenila
                 * nakon što je korisnik otvorio potvrdu
                 * za premještanje.
                 */

                if (
                    ! $current
                    || (int) $current->getKey()
                        !== $expectedAssignmentId
                ) {
                    throw ValidationException::withMessages([
                        'resources' =>
                            $definition['model'] === Machine::class
                                ? 'Trenutna dodjela opreme se promijenila. Osvježite podatke i pokušajte ponovno.'
                                : 'Trenutna dodjela resursa se promijenila. Osvježite podatke i pokušajte ponovno.',
                    ]);
                }

                if (
                    (int) $current->work_location_id
                    === (int) $target->getKey()
                ) {
                    throw ValidationException::withMessages([
                        'resources' =>
                            $definition['model'] === Machine::class
                                ? 'Radna oprema već se nalazi na odabranoj lokaciji.'
                                : 'Odabrani resurs već se nalazi na ovoj lokaciji.',
                    ]);
                }

                /*
                 * Korisnik mora imati pravo uređivanja
                 * i izvorne i odredišne lokacije.
                 */

                $source =
                    WorkLocation::query()
                        ->whereKey(
                            $current->work_location_id
                        )
                        ->where(
                            'user_id',
                            $target->user_id
                        )
                        ->lockForUpdate()
                        ->firstOrFail();

                abort_unless(
                    WorkLocationResource::canEdit($source),
                    403
                );

                /*
                 * Obje promjene izvršavaju se unutar
                 * iste transakcije baze podataka.
                 */

                $transferredAt = now();

                $this->endAssignment(
                    $current,
                    'transfer',
                    $transferredAt
                );

                $this->createAssignment(
                    $definition,
                    $target,
                    $resource,
                    $notes,
                    $transferredAt
                );
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Provjera korisnika i zaključavanje lokacije
    |--------------------------------------------------------------------------
    */

    protected function lockLocation(
        WorkLocation $record
    ): WorkLocation {
        $user = Auth::user();

        abort_unless(
            $user instanceof User,
            403
        );

        abort_unless(
            $user->isSuperAdmin()
            || (int) $record->user_id
                === (int) $user->ownerId(),
            403
        );

        abort_unless(
            WorkLocationResource::canEdit($record),
            403
        );

        /*
         * Serijalizacija promjena dodjela unutar
         * iste organizacije.
         */

        User::query()
            ->whereKey($record->user_id)
            ->lockForUpdate()
            ->firstOrFail();

        $location = WorkLocation::query()
            ->whereKey($record->getKey())
            ->where(
                'user_id',
                $record->user_id
            )
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            WorkLocationResource::canEdit($location),
            403
        );

        return $location;
    }

    /*
    |--------------------------------------------------------------------------
    | Provjera dostupnosti lokacije
    |--------------------------------------------------------------------------
    */

    protected function ensureAvailable(
        WorkLocation $location
    ): void {
        if (! $location->isAvailableForAssignments()) {
            throw ValidationException::withMessages([
                'resources' =>
                    'Dodjela je moguća samo na aktivnu, nearhiviranu lokaciju.',
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Provjera matičnog resursa i vlasništva
    |--------------------------------------------------------------------------
    */

    protected function lockResource(
        array $definition,
        WorkLocation $location,
        int $resourceId
    ): Model {
        $modelClass = $definition['model'];

        $resourceClass = $definition['resource'];

        abort_unless(
            $resourceClass::canViewAny(),
            403
        );

        $resource = $modelClass::query()
            ->whereKey($resourceId)
            ->where(
                'user_id',
                $location->user_id
            )
            ->lockForUpdate()
            ->first();

        if (! $resource) {
            throw ValidationException::withMessages([
                'resources' =>
                    'Odabrani resurs nije dostupan.',
            ]);
        }

        abort_unless(
            $resourceClass::canView($resource)
            && $resourceClass::canEdit($resource),
            403
        );

        return $resource;
    }

    /*
    |--------------------------------------------------------------------------
    | Spremanje nove dodjele
    |--------------------------------------------------------------------------
    */

    protected function createAssignment(
        array $definition,
        WorkLocation $location,
        Model $resource,
        ?string $notes = null,
        ?\DateTimeInterface $assignedAt = null
    ): Model {
        $assignmentClass =
            $definition['assignment'];

        return $assignmentClass::query()->create([

            'work_location_id' =>
                $location->getKey(),

            $definition['foreign_key'] =>
                $resource->getKey(),

            $definition['snapshot_key'] =>
                $resource->getKey(),

            $definition['name_key'] =>
                $this->resourceLabel(
                    $resource,
                    $definition
                ),

            'assigned_at' =>
                $assignedAt ?? now(),

            'assigned_by_user_id' =>
                Auth::id(),

            'notes' =>
                $notes,

        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Zaključivanje postojeće dodjele
    |--------------------------------------------------------------------------
    */

    protected function endAssignment(
        Model $assignment,
        string $reason,
        ?\DateTimeInterface $endedAt = null
    ): void {
        $assignment->ended_at =
            $endedAt ?? now();

        $assignment->ended_by_user_id =
            Auth::id();

        $assignment->end_reason =
            $reason;

        $assignment->saveOrFail();
    }

        /*
    |--------------------------------------------------------------------------
    | Zakljucivanje dodjela nakon brisanja maticnog resursa
    |--------------------------------------------------------------------------
    */

    public function closeDeletedResourceAssignments(
        Model $resource
    ): int {
        $resourceId = (int) $resource->getKey();

         $ownerId = (int) $resource->getRawOriginal(
            'user_id'
        );

        if ($resourceId <= 0 || $ownerId <= 0) {
            return 0;
        }

        foreach ($this->types() as $type) {

            $definition = $this->definition($type);

            if (! is_a($resource, $definition['model'])) {
                continue;
            }

            $assignmentClass =
                $definition['assignment'];

            $foreignKey =
                $definition['foreign_key'];

            $snapshotKey =
                $definition['snapshot_key'];

            /*
             * Obuhvacamo samo lokacije iste organizacije.
             * Ukljucujemo i arhivirane ili soft-deleted
             * lokacije radi zastite integriteta.
             */

            $locationIds = WorkLocation::withTrashed()
                ->where('user_id', $ownerId)
                ->select('id');

            /*
             * Povijesni identifikator ostaje sacuvan
             * i nakon fizickog brisanja maticnog zapisa.
             */

            return $assignmentClass::query()
                ->whereIn(
                    'work_location_id',
                    $locationIds
                )
                ->where(
                    $snapshotKey,
                    $resourceId
                )
                ->where(
                    function ($query) use (
                        $foreignKey,
                        $resourceId
                    ) {

                        $query
                            ->where(
                                $foreignKey,
                                $resourceId
                            )
                            ->orWhereNull($foreignKey);
                    }
                )
                ->open()
                ->update([
                    'ended_at' => now(),

                    'ended_by_user_id' =>
                        Auth::id(),

                    'end_reason' =>
                        'resource_deleted',
                ]);
        }

        return 0;
    }
}
