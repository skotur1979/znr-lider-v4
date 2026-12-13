<?php

namespace App\Filament\Resources\WorkLocations;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\WorkLocations\Pages;
use App\Filament\Resources\WorkLocations\RelationManagers\EmployeeAssignmentsRelationManager;
use App\Filament\Resources\WorkLocations\RelationManagers\MachineAssignmentsRelationManager;
use App\Filament\Resources\WorkLocations\RelationManagers\FireAssignmentsRelationManager;
use App\Filament\Resources\WorkLocations\RelationManagers\ChemicalAssignmentsRelationManager;
use App\Filament\Resources\WorkLocations\RelationManagers\FirstAidKitAssignmentsRelationManager;
use App\Filament\Resources\WorkLocations\RelationManagers\MiscellaneousAssignmentsRelationManager;
use App\Filament\Resources\WorkLocations\RelationManagers\DocumentationAssignmentsRelationManager;
use App\Filament\Resources\WorkLocations\Schemas\WorkLocationForm;
use App\Filament\Resources\WorkLocations\Schemas\WorkLocationInfolist;
use App\Filament\Resources\WorkLocations\Tables\WorkLocationsTable;
use App\Models\Employee;
use App\Models\WorkLocation;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkLocationResource extends BaseResource
{
    protected static ?string $model = WorkLocation::class;

    protected static bool $usesSoftDeletes = true;

    protected static bool $hasOwnership = true;

    protected static ?string $slug = 'lokacije-i-radilista';

    protected static ?string $navigationLabel =
        'Lokacije i Gradilišta';

    protected static ?string $modelLabel =
        'Lokacija ili Gradilište';

    protected static ?string $pluralModelLabel =
        'Lokacije i Gradilišta';

    protected static \BackedEnum|string|null $navigationIcon =
        'heroicon-o-map-pin';

    protected static ?int $navigationSort = 1;

    protected static function getModuleKey(): ?string
    {
        return 'work_locations';
    }

    /*
    |--------------------------------------------------------------------------
    | Osnovni query i zaštita pristupa
    |--------------------------------------------------------------------------
    */

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereNull('work_locations.deleted_at');
    }

    public static function canView(Model $record): bool
    {
        return $record instanceof WorkLocation
            && ! $record->trashed()
            && static::canViewAny()
            && parent::canView($record);
    }

    public static function canCreate(): bool
    {
        return static::canViewAny()
            && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof WorkLocation
            && ! $record->isArchived()
            && static::canView($record)
            && parent::canEdit($record);
    }

    /*
     * Brisanje, arhiviranje i vraćanje zapisa
     * omogućit ćemo nakon implementacije
     * relacijskih tablica i povijesti dodjela.
     */

    public static function canDelete(Model $record): bool
    {
        return $record instanceof WorkLocation
            && ! $record->trashed()
            && static::canView($record)
            && parent::canDelete($record);
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canForceDelete(Model $record): bool
    {
        return false;
    }

    public static function canForceDeleteAny(): bool
    {
        return false;
    }

    public static function canRestore(Model $record): bool
    {
        return false;
    }

    public static function canRestoreAny(): bool
    {
        return false;
    }

    /*
    |--------------------------------------------------------------------------
    | Form, table i infolist
    |--------------------------------------------------------------------------
    */

    public static function form(Schema $schema): Schema
    {
        return WorkLocationForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return WorkLocationsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return WorkLocationInfolist::configure($schema);
    }

    /*
    |--------------------------------------------------------------------------
    | Odgovorna osoba iz evidencije zaposlenika
    |--------------------------------------------------------------------------
    */

    public static function responsibleEmployeeOptions(
        ?WorkLocation $record = null
    ): array {
        if (! EmployeeResource::canViewAny()) {
            return [];
        }

        $ownerId =
            $record?->user_id
            ?? static::defaultUserId();

        if (! $ownerId) {
            return [];
        }

        return EmployeeResource::getEloquentQuery()
            ->withTrashed()
            ->where('employees.user_id', $ownerId)
            ->where(function (Builder $query) use ($record): void {
                $query->whereNull('employees.deleted_at');

                if ($record?->responsible_employee_id) {
                    $query->orWhere(
                        'employees.id',
                        $record->responsible_employee_id
                    );
                }
            })
            ->orderBy('employees.name')
            ->get()
            ->filter(
                fn (Employee $employee): bool =>
                    EmployeeResource::canView($employee)
            )
            ->mapWithKeys(
                fn (Employee $employee): array => [
                    $employee->getKey() =>
                        $employee->name
                        . (
                            $employee->trashed()
                                ? ' (arhiviran)'
                                : ''
                        ),
                ]
            )
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Sigurna priprema podataka prije spremanja
    |--------------------------------------------------------------------------
    */

    public static function prepareFormData(
        array $data,
        ?WorkLocation $record = null
    ): array {
        $allowedFields = [
            'name',
            'code',
            'type',
            'address',
            'postal_code',
            'city',
            'country',
            'responsible_employee_id',
            'responsible_name',
            'responsible_position',
            'responsible_phone',
            'responsible_email',
            'start_date',
            'planned_end_date',
            'client',
            'project_number',
            'description',
            'notes',
        ];

        $data = array_intersect_key(
            $data,
            array_flip($allowedFields)
        );

                /*
         * Status lokacije, stvarni završetak i arhiviranje
         * mijenjaju se isključivo kroz lifecycle servis.
         */

        unset(
            $data['status'],
            $data['actual_end_date'],
            $data['archived_at']
        );

        if ($record) {
            abort_unless(static::canEdit($record), 403);

            $ownerId = $record->user_id;
        } else {
            abort_unless(static::canCreate(), 403);

            $data = static::fillOwnershipData($data);

            $ownerId = $data['user_id'] ?? null;

            $data['status'] =
                WorkLocation::STATUS_ACTIVE;
        }

        abort_unless((int) $ownerId > 0, 403);

        /*
         * Podkorisnik bez prava pregleda zaposlenika
         * ne može mijenjati postojeću poveznicu.
         */

        if (! EmployeeResource::canViewAny()) {
            unset($data['responsible_employee_id']);

            if ($record?->responsible_employee_id) {
                unset($data['responsible_name']);
            }

            return $data;
        }

        $employeeId = array_key_exists(
            'responsible_employee_id',
            $data
        )
            ? $data['responsible_employee_id']
            : $record?->responsible_employee_id;

        if (filled($employeeId)) {
            $employeeChanged =
                ! $record
                || (int) $employeeId
                    !== (int) $record->responsible_employee_id;

            if ($employeeChanged) {
                $employee = EmployeeResource::getEloquentQuery()
                    ->withoutTrashed()
                    ->where('employees.user_id', $ownerId)
                    ->whereKey($employeeId)
                    ->first();

                if (
                    ! $employee
                    || ! EmployeeResource::canView($employee)
                ) {
                    throw ValidationException::withMessages([
                        'data.responsible_employee_id' =>
                            'Odabrana odgovorna osoba nije dostupna.',
                    ]);
                }
            }

            unset($data['responsible_name']);
        }

        return $data;
    }

        /*
    |--------------------------------------------------------------------------
    | Povezane evidencije lokacije
    |--------------------------------------------------------------------------
    */

    public static function getRelations(): array
    {
        return [
            'employees' =>
                EmployeeAssignmentsRelationManager::class,

            'machines' =>
                MachineAssignmentsRelationManager::class,

            'fires' =>
                FireAssignmentsRelationManager::class,

            'chemicals' =>
                ChemicalAssignmentsRelationManager::class,

            'first_aid' =>
                FirstAidKitAssignmentsRelationManager::class,

            'miscellaneous' =>
                MiscellaneousAssignmentsRelationManager::class,

            'documentation' =>
                DocumentationAssignmentsRelationManager::class,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Stranice modula
    |--------------------------------------------------------------------------
    */

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListWorkLocations::route('/'),

            'create' => Pages\CreateWorkLocation::route('/create'),

            'view' => Pages\ViewWorkLocation::route('/{record}'),

            'edit' => Pages\EditWorkLocation::route('/{record}/edit'),
        ];
    }
}
