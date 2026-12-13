<?php

namespace App\Filament\Resources\WorkLocations\Actions;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Machines\MachineResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\Employee;
use App\Models\Machine;
use App\Models\User;
use App\Models\WorkLocation;
use App\Models\WorkLocationEmployee;
use App\Models\WorkLocationMachine;
use App\Services\WorkLocationAssignmentService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class ManageWorkLocationsAction
{
    /*
    |--------------------------------------------------------------------------
    | Konfiguracija matičnih modula
    |--------------------------------------------------------------------------
    */

    protected static function definition(
        string $type
    ): array {
        return match ($type) {

            WorkLocationAssignmentService::EMPLOYEES => [
                'model' => Employee::class,
                'resource' => EmployeeResource::class,
                'assignment' => WorkLocationEmployee::class,
                'foreign_key' => 'employee_id',
                'single_location' => false,
            ],

            WorkLocationAssignmentService::MACHINES => [
                'model' => Machine::class,
                'resource' => MachineResource::class,
                'assignment' => WorkLocationMachine::class,
                'foreign_key' => 'machine_id',
                'single_location' => true,
            ],

            WorkLocationAssignmentService::FIRES,
            WorkLocationAssignmentService::CHEMICALS,
            WorkLocationAssignmentService::FIRST_AID,
            WorkLocationAssignmentService::MISCELLANEOUS,
            WorkLocationAssignmentService::DOCUMENTATION =>
                app(
                    WorkLocationAssignmentService::class
                )->definition($type),

            default => throw new \InvalidArgumentException(
                'Nepodržana vrsta resursa.'
            ),
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Provjera matičnog zapisa i prava pregleda
    |--------------------------------------------------------------------------
    */

    protected static function accessibleRecord(
        Model $record,
        string $type
    ): ?Model {
        $definition = static::definition($type);

        $modelClass = $definition['model'];

        $resourceClass = $definition['resource'];

        $user = Auth::user();

        if (
            ! $user instanceof User
            || ! $record instanceof $modelClass
            || (int) $record->user_id <= 0
            || ! WorkLocationResource::canViewAny()
            || ! $resourceClass::canViewAny()
        ) {
            return null;
        }

        if (
            ! $user->isSuperAdmin()
            && (int) $record->user_id
                !== (int) $user->ownerId()
        ) {
            return null;
        }


        $query = $resourceClass::getEloquentQuery();

        if (
            in_array(
                \Illuminate\Database\Eloquent\SoftDeletes::class,
                class_uses_recursive($modelClass),
                true
            )
        ) {
            $query->withoutTrashed();
        }

        $fresh = $query
            ->whereKey($record->getKey())
            ->where('user_id', $record->user_id)
            ->first();

        if (
            ! $fresh
            || ! $resourceClass::canView($fresh)
        ) {
            return null;
        }

        return $fresh;
    }

    /*
    |--------------------------------------------------------------------------
    | Provjera prava upravljanja dodjelama
    |--------------------------------------------------------------------------
    */

    protected static function canManage(
        Model $record,
        string $type
    ): bool {
        $fresh = static::accessibleRecord(
            $record,
            $type
        );

        $user = Auth::user();

        $resourceClass =
            static::definition($type)['resource'];

        return $fresh !== null
            && $user instanceof User
            && $resourceClass::canEdit($fresh)
            && (
                $user->isSuperAdmin()
                || $user->hasModulePermission(
                    'work_locations',
                    'update'
                )
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Dodjele konkretnog matičnog resursa
    |--------------------------------------------------------------------------
    */

    protected static function assignments(
        Model $record,
        string $type
    ): Builder {
        $fresh = static::accessibleRecord(
            $record,
            $type
        );

        abort_unless($fresh !== null, 403);

        $definition = static::definition($type);

        $assignmentClass =
            $definition['assignment'];

        return $assignmentClass::query()
            ->where(
                $definition['foreign_key'],
                $fresh->getKey()
            )
            ->whereHas(
                'workLocation',
                fn (Builder $query): Builder =>
                    $query->where(
                        'user_id',
                        $fresh->user_id
                    )
            )
            ->with('workLocation');
    }

    /*
    |--------------------------------------------------------------------------
    | Prikaz trenutnih dodjela i povijesti
    |--------------------------------------------------------------------------
    */

    protected static function historyHtml(
        Model $record,
        string $type
    ): HtmlString {
        $query = static::assignments(
            $record,
            $type
        );

        $open = (clone $query)
            ->open()
            ->latest('assigned_at')
            ->get();

        $ended = (clone $query)
            ->ended()
            ->latest('ended_at')
            ->limit(20)
            ->get();

        $render = static function (
            $assignments
        ): string {

            $items = [];

            foreach ($assignments as $assignment) {

                $location =
                    $assignment->workLocation;

                if (
                    ! $location
                    || ! WorkLocationResource::canView(
                        $location
                    )
                ) {
                    continue;
                }

                $period =
                    $assignment->assigned_at
                        ->format('d.m.Y. H:i');

                if ($assignment->ended_at) {
                    $period .= ' – '
                        . $assignment->ended_at
                            ->format('d.m.Y. H:i');
                }

                $url = WorkLocationResource::getUrl(
                    'view',
                    ['record' => $location]
                );

                $items[] =
                    '<li>'
                    . '<a href="' . e($url) . '"'
                    . ' target="_blank"'
                    . ' rel="noopener noreferrer"'
                    . ' style="font-weight:600;'
                    . 'color:#d97706;">'
                    . e($location->name)
                    . '</a>'
                    . ' — '
                    . e($period)
                    . '</li>';
            }

            return $items === []
                ? '<p>Nema evidentiranih dodjela.</p>'
                : '<ul>' . implode('', $items) . '</ul>';
        };

        return new HtmlString(
            '<strong>Trenutne dodjele</strong>'
            . $render($open)
            . '<br>'
            . '<strong>Posljednjih 20 završenih dodjela</strong>'
            . $render($ended)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Odabir postojeće dodjele
    |--------------------------------------------------------------------------
    */

    protected static function openAssignmentOptions(
        Model $record,
        string $type
    ): array {
        if (! static::canManage($record, $type)) {
            return [];
        }

        return static::assignments($record, $type)
            ->open()
            ->get()
            ->filter(
                fn (Model $assignment): bool =>
                    $assignment->workLocation !== null
                    && WorkLocationResource::canEdit(
                        $assignment->workLocation
                    )
            )
            ->mapWithKeys(
                fn (Model $assignment): array => [
                    $assignment->getKey() =>
                        $assignment->workLocation->name
                        . ' — od '
                        . $assignment->assigned_at
                            ->format('d.m.Y.'),
                ]
            )
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Dostupne odredišne lokacije
    |--------------------------------------------------------------------------
    */

    protected static function destinationOptions(
        Model $record,
        string $type
    ): array {
        if (! static::canManage($record, $type)) {
            return [];
        }

        $assignedLocationIds =
            static::assignments($record, $type)
                ->open()
                ->pluck('work_location_id')
                ->all();

        return WorkLocationResource::getEloquentQuery()
            ->where('user_id', $record->user_id)
            ->where(
                'status',
                WorkLocation::STATUS_ACTIVE
            )
            ->whereNull('archived_at')
            ->whereNotIn(
                'id',
                $assignedLocationIds
            )
            ->orderBy('name')
            ->get()
            ->filter(
                fn (WorkLocation $location): bool =>
                    WorkLocationResource::canEdit(
                        $location
                    )
                    && $location->isAvailableForAssignments()
            )
            ->mapWithKeys(
                fn (WorkLocation $location): array => [
                    $location->getKey() =>
                        $location->name
                        . (
                            filled($location->city)
                                ? ' — ' . $location->city
                                : ''
                        ),
                ]
            )
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Dostupne radnje
    |--------------------------------------------------------------------------
    */

    protected static function operationOptions(
        Model $record,
        string $type
    ): array {
        if (! static::canManage($record, $type)) {
            return [];
        }

        $definition = static::definition($type);

        $open = static::openAssignmentOptions(
            $record,
            $type
        );

        $options = [];

        if (
            ! $definition['single_location']
            || $open === []
        ) {
            $options['assign'] =
                'Dodijeli lokaciju';
        }

        if ($open !== []) {

            $options['release'] =
                'Razduži s lokacije';

            if ($definition['single_location']) {
                $options['transfer'] =
                    'Premjesti na drugu lokaciju';
            }
        }

        return $options;
    }

    /*
    |--------------------------------------------------------------------------
    | Izvršavanje odabrane radnje
    |--------------------------------------------------------------------------
    */

    protected static function execute(
        Model $record,
        string $type,
        array $data
    ): void {
        abort_unless(
            static::canManage($record, $type),
            403
        );

        $record = static::accessibleRecord(
            $record,
            $type
        );

        abort_unless($record !== null, 403);

        $data = Validator::make(
            $data,
            [
                'operation' => [
                    'required',
                    'in:assign,release,transfer',
                ],
                'destination_id' => [
                    'required_if:operation,assign,transfer',
                    'nullable',
                    'integer',
                    'min:1',
                ],
                'assignment_id' => [
                    'required_if:operation,release,transfer',
                    'nullable',
                    'integer',
                    'min:1',
                ],
                'notes' => [
                    'nullable',
                    'string',
                    'max:2000',
                ],
            ]
        )->validate();

        $operation = $data['operation'];

        $definition = static::definition($type);

        $service = app(
            WorkLocationAssignmentService::class
        );

        $assignment = null;

        $destination = null;

        /*
         * Provjera postojeće dodjele.
         */

        if (
            in_array(
                $operation,
                ['release', 'transfer'],
                true
            )
        ) {
            $assignment =
                static::assignments($record, $type)
                    ->open()
                    ->whereKey(
                        $data['assignment_id']
                    )
                    ->first();

            if (
                ! $assignment
                || ! $assignment->workLocation
            ) {
                throw ValidationException::withMessages([
                    'assignment_id' =>
                        'Dodjela više nije dostupna. Osvježite podatke.',
                ]);
            }

            abort_unless(
                WorkLocationResource::canEdit(
                    $assignment->workLocation
                ),
                403
            );
        }

        /*
         * Provjera odredišne lokacije.
         */

        if (
            in_array(
                $operation,
                ['assign', 'transfer'],
                true
            )
        ) {
            $destination =
                WorkLocationResource::getEloquentQuery()
                    ->where(
                        'user_id',
                        $record->user_id
                    )
                    ->whereKey(
                        $data['destination_id']
                    )
                    ->firstOrFail();

            abort_unless(
                WorkLocationResource::canEdit(
                    $destination
                ),
                403
            );
        }

        /*
         * Koristimo postojeći servis dodjela.
         */

        switch ($operation) {

            case 'assign':

                $service->assign(
                    $destination,
                    $type,
                    [$record->getKey()],
                    $data['notes'] ?? null
                );

                break;

            case 'release':

                $service->release(
                    $assignment->workLocation,
                    $type,
                    (int) $assignment->getKey()
                );

                break;

            case 'transfer':

                abort_unless(
                    $definition['single_location'],
                    403
                );

                $service->transferResource(
                    $destination,
                    $type,
                    (int) $record->getKey(),
                    (int) $assignment->getKey(),
                    $data['notes'] ?? null
                );

                break;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Filament akcija
    |--------------------------------------------------------------------------
    */

    public static function make(
        Model $record,
        string $type
    ): Action {
        $action = Action::make(
            'manageWorkLocations'
        )
            ->label('Lokacije i Gradilišta')
            ->icon('heroicon-o-map-pin')
            ->color('gray')
            ->visible(
                fn (): bool =>
                    static::accessibleRecord(
                        $record,
                        $type
                    ) !== null
            )
            ->modalHeading(
                'Lokacije i Gradilišta'
            )
            ->modalSubmitActionLabel(
                'Potvrdi radnju'
            )
            ->modalWidth('lg');

        $history = TextEntry::make(
            'work_location_history'
        )
            ->hiddenLabel()
            ->state(
                fn (): HtmlString =>
                    static::historyHtml(
                        $record,
                        $type
                    )
            )
            ->html()
            ->columnSpanFull();

        /*
         * Korisnik koji ima samo pregled
         * može vidjeti dodjele, ali ih ne može
         * mijenjati.
         */

        if (! static::canManage($record, $type)) {

            return $action
                ->schema([$history])
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(
                    'Zatvori'
                );
        }

        return $action
            ->schema([

                $history,

                Select::make('operation')
                    ->label('Odaberite radnju')
                    ->options(
                        fn (): array =>
                            static::operationOptions(
                                $record,
                                $type
                            )
                    )
                    ->required()
                    ->native(false)
                    ->live()
                    ->columnSpanFull(),

                Select::make('assignment_id')
                    ->label('Trenutna dodjela')
                    ->options(
                        fn (): array =>
                            static::openAssignmentOptions(
                                $record,
                                $type
                            )
                    )
                    ->visible(
                        fn (Get $get): bool =>
                            in_array(
                                $get('operation'),
                                ['release', 'transfer'],
                                true
                            )
                    )
                    ->required(
                        fn (Get $get): bool =>
                            in_array(
                                $get('operation'),
                                ['release', 'transfer'],
                                true
                            )
                    )
                    ->searchable()
                    ->native(false)
                    ->columnSpanFull(),

                Select::make('destination_id')
                    ->label('Odredišna lokacija')
                    ->options(
                        fn (): array =>
                            static::destinationOptions(
                                $record,
                                $type
                            )
                    )
                    ->visible(
                        fn (Get $get): bool =>
                            in_array(
                                $get('operation'),
                                ['assign', 'transfer'],
                                true
                            )
                    )
                    ->required(
                        fn (Get $get): bool =>
                            in_array(
                                $get('operation'),
                                ['assign', 'transfer'],
                                true
                            )
                    )
                    ->searchable()
                    ->native(false)
                    ->columnSpanFull(),

                Textarea::make('notes')
                    ->label('Napomena')
                    ->maxLength(2000)
                    ->rows(3)
                    ->visible(
                        fn (Get $get): bool =>
                            in_array(
                                $get('operation'),
                                ['assign', 'transfer'],
                                true
                            )
                    )
                    ->columnSpanFull(),

            ])
            ->action(
                function (
                    array $data,
                    Action $action
                ) use (
                    $record,
                    $type
                ): void {

                    try {

                        static::execute(
                            $record,
                            $type,
                            $data
                        );

                    } catch (ValidationException $exception) {

                        Notification::make()
                            ->title(
                                'Radnja nije izvršena'
                            )
                            ->body(
                                collect(
                                    $exception->errors()
                                )
                                    ->flatten()
                                    ->first()
                            )
                            ->danger()
                            ->send();

                        $action->halt();

                        return;
                    }

                    Notification::make()
                        ->title(
                            'Dodjela je uspješno ažurirana'
                        )
                        ->success()
                        ->send();
                }
            );
    }
}
