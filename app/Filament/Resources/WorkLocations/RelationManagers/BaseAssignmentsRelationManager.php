<?php

namespace App\Filament\Resources\WorkLocations\RelationManagers;

use App\Filament\Resources\WorkLocations\Pages\ViewWorkLocation;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\WorkLocationAssignmentService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

abstract class BaseAssignmentsRelationManager extends RelationManager
{
    protected const ASSIGNMENT_TYPE = '';

    protected const ASSIGNMENT_MODEL = '';

    protected const SOURCE_RESOURCE = '';

    protected const SOURCE_RELATION = '';

    protected const FOREIGN_KEY = '';

    protected const SNAPSHOT_NAME = '';

    protected const ASSIGN_LABEL = 'Dodijeli resurse';

    protected const RESOURCE_LABEL = 'Resursi';

    /*
    |--------------------------------------------------------------------------
    | Zajednička konfiguracija matičnog modula
    |--------------------------------------------------------------------------
    */

    protected function assignmentDefinition(): array
    {
        return app(
            WorkLocationAssignmentService::class
        )->definition(
            static::ASSIGNMENT_TYPE
        );
    }

    protected function sourceUsesSoftDeletes(): bool
    {
        $resourceClass = static::SOURCE_RESOURCE;

        return in_array(
            \Illuminate\Database\Eloquent\SoftDeletes::class,
            class_uses_recursive(
                $resourceClass::getModel()
            ),
            true
        );
    }

    protected function supportsTransfer(): bool
    {
        return $this->assignmentDefinition()['single_location'];
    }

    /*
    |--------------------------------------------------------------------------
    | Vidljivost povezane evidencije
    |--------------------------------------------------------------------------
    */

    public static function canViewForRecord(
        Model $ownerRecord,
        string $pageClass
    ): bool {
        $resourceClass = static::SOURCE_RESOURCE;

        return $ownerRecord instanceof WorkLocation
            && $pageClass === ViewWorkLocation::class
            && WorkLocationResource::canView($ownerRecord)
            && $resourceClass::canViewAny();
    }

    /*
    |--------------------------------------------------------------------------
    | Upravljanje dodjelama
    |--------------------------------------------------------------------------
    */

    public function isReadOnly(): bool
    {
        return ! $this->canManageAssignments();
    }

    protected function location(): WorkLocation
    {
        return $this->getOwnerRecord();
    }

    protected function canManageAssignments(): bool
    {
        $user = Auth::user();

        $resourceClass = static::SOURCE_RESOURCE;

        return $user instanceof User
            && WorkLocationResource::canEdit(
                $this->location()
            )
            && $resourceClass::canViewAny()
            && (
                $user->isSuperAdmin()
                || $user->hasModulePermission(
                    static::ASSIGNMENT_TYPE,
                    'update'
                )
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Dostupni resursi za dodjelu
    |--------------------------------------------------------------------------
    */

    protected function assignmentOptions(): array
    {
        if (
            ! $this->canManageAssignments()
            || ! $this->location()
                ->isAvailableForAssignments()
        ) {
            return [];
        }

        $resourceClass = static::SOURCE_RESOURCE;

        $assignmentClass = static::ASSIGNMENT_MODEL;

        $foreignKey = static::FOREIGN_KEY;

        $location = $this->location();

        $modelClass = $resourceClass::getModel();

        $tableName = (new $modelClass())->getTable();

        $assignedIds = $assignmentClass::query()
            ->open()
            ->whereNotNull($foreignKey)
            ->select($foreignKey);

        /*
         * Kod zaposlenika isključujemo samo one
         * već dodijeljene trenutnoj lokaciji.
         *
         * Kod opreme isključujemo sve koji imaju
         * otvorenu dodjelu bilo kojoj lokaciji.
         */

        if (! $this->supportsTransfer()) {
            $assignedIds->where(
                'work_location_id',
                $location->getKey()
            );
        }


        $definition =
            $this->assignmentDefinition();

        $titleColumn =
            $definition['title_column'] ?? 'name';

        $query = $resourceClass::getEloquentQuery();

        if ($this->sourceUsesSoftDeletes()) {
            $query->withoutTrashed();
        }

        return $query
            ->where(
                $tableName . '.user_id',
                $location->user_id
            )
            ->whereNotIn(
                $tableName . '.id',
                $assignedIds
            )
            ->orderBy(
                $tableName . '.' . $titleColumn
            )
            ->get()
            ->filter(
                fn (Model $record): bool =>
                    $resourceClass::canView($record)
                    && $resourceClass::canEdit($record)
            )
            ->mapWithKeys(
                function (Model $record): array {

                    $name = app(
                        WorkLocationAssignmentService::class
                    )->resourceLabel(
                        $record,
                        $this->assignmentDefinition()
                    );

                    if (
                        static::ASSIGNMENT_TYPE
                        === WorkLocationAssignmentService::MACHINES
                        && filled($record->inventory_number)
                    ) {
                        $name .= ' — '
                            . $record->inventory_number;
                    }

                    if (
                        static::ASSIGNMENT_TYPE
                        === WorkLocationAssignmentService::EMPLOYEES
                        && filled($record->job_title)
                    ) {
                        $name .= ' — '
                            . $record->job_title;
                    }

                    return [
                        $record->getKey() => $name,
                    ];
                }
            )
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Pristup povezanom matičnom zapisu
    |--------------------------------------------------------------------------
    */

    protected function availableResource(
        Model $assignment
    ): ?Model {
        $resourceClass = static::SOURCE_RESOURCE;

        $relation = static::SOURCE_RELATION;

        $resource = $assignment->{$relation};

        if (
            ! $resourceClass::canViewAny()
            || ! $resource instanceof Model
            || (int) $resource->user_id
                !== (int) $this->location()->user_id
            || ! $resourceClass::canView($resource)
        ) {
            return null;
        }

        return $resource;
    }

    protected function canChangeAssignment(
        Model $assignment
    ): bool {
        if (
            ! $this->canManageAssignments()
            || ! $assignment->isOpen()
            || (int) $assignment->work_location_id
                !== (int) $this->location()->getKey()
        ) {
            return false;
        }

        $resource = $this->availableResource(
            $assignment
        );

        $resourceClass = static::SOURCE_RESOURCE;

        return $resource !== null
            && $resourceClass::canEdit($resource);
    }

    /*
    |--------------------------------------------------------------------------
    | Dostupne lokacije za premještanje
    |--------------------------------------------------------------------------
    */

    protected function destinationOptions(): array
    {
        if (! $this->canManageAssignments()) {
            return [];
        }

        return WorkLocationResource::getEloquentQuery()
            ->where(
                'user_id',
                $this->location()->user_id
            )
            ->where(
                'id',
                '!=',
                $this->location()->getKey()
            )
            ->where(
                'status',
                WorkLocation::STATUS_ACTIVE
            )
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get()
            ->filter(
                fn (WorkLocation $record): bool =>
                    WorkLocationResource::canEdit($record)
                    && $record->isAvailableForAssignments()
            )
            ->mapWithKeys(
                fn (WorkLocation $record): array => [
                    $record->getKey() => $record->name,
                ]
            )
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Status pojedinačne dodjele
    |--------------------------------------------------------------------------
    */

    protected function assignmentStatus(
        Model $assignment
    ): string {
        if (! $assignment->isOpen()) {
            return 'Završena';
        }

        if (
            $this->availableResource($assignment)
            === null
        ) {
            return 'Resurs nedostupan';
        }

        return 'Aktivna';
    }

    /*
    |--------------------------------------------------------------------------
    | Izvršavanje akcija i obavijesti
    |--------------------------------------------------------------------------
    */

    protected function executeAssignmentAction(
        Action $action,
        \Closure $callback,
        string $successMessage
    ): void {
        try {

            $callback();

        } catch (ValidationException $exception) {

            Notification::make()
                ->title('Radnja nije izvršena')
                ->body(
                    collect($exception->errors())
                        ->flatten()
                        ->first()
                )
                ->danger()
                ->send();

            $action->halt();

            return;
        }

        Notification::make()
            ->title($successMessage)
            ->success()
            ->send();
    }

    /*
    |--------------------------------------------------------------------------
    | Tablica dodijeljenih resursa
    |--------------------------------------------------------------------------
    */

    public function table(Table $table): Table
    {
        return $table

            /*
             * Dodatna zaštita od prikaza matičnog
             * resursa koji pripada drugoj organizaciji.
             */

            ->modifyQueryUsing(
                function (Builder $query): Builder {

                    $resourceClass = static::SOURCE_RESOURCE;

                    abort_unless(
                        WorkLocationResource::canView(
                            $this->location()
                        )
                        && $resourceClass::canViewAny(),
                        403
                    );

                    $ownerId = $this->location()->user_id;

                    $relation = static::SOURCE_RELATION;

                    $foreignKey = static::FOREIGN_KEY;

                    return $query
                        ->with($relation)
                        ->where(
                            function (Builder $query) use (
                                $ownerId,
                                $relation,
                                $foreignKey
                            ): void {

                                $query
                                    ->whereNull($foreignKey)

                                    ->orWhereHas(
                                        $relation,
                                        function (
                                            Builder $related
                                        ) use ($ownerId): Builder {

                                            if (
                                                $this->sourceUsesSoftDeletes()
                                            ) {
                                                $related->withTrashed();
                                            }

                                            return $related->where(
                                                'user_id',
                                                $ownerId
                                            );
                                        }
                                    );
                            }
                        );
                }
            )

            ->recordTitleAttribute(
                static::SNAPSHOT_NAME
            )

            ->defaultSort('assigned_at', 'desc')

            ->columns([

                TextColumn::make(static::SNAPSHOT_NAME)
                    ->label('Naziv')
                    ->weight('bold')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->url(
                        function (Model $record): ?string {

                            $resource =
                                $this->availableResource(
                                    $record
                                );

                            if (! $resource) {
                                return null;
                            }

                            $resourceClass =
                                static::SOURCE_RESOURCE;

                            return $resourceClass::getUrl(
                                'view',
                                ['record' => $resource]
                            );
                        }
                    )
                    ->openUrlInNewTab(),

                TextColumn::make('assigned_at')
                    ->label('Datum dodjele')
                    ->dateTime('d.m.Y. H:i')
                    ->sortable(),

                TextColumn::make('ended_at')
                    ->label('Datum razduživanja')
                    ->dateTime('d.m.Y. H:i')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('assignment_status')
                    ->label('Status')
                    ->state(
                        fn (Model $record): string =>
                            $this->assignmentStatus(
                                $record
                            )
                    )
                    ->badge()
                    ->color(
                        fn (string $state): string =>
                            match ($state) {
                                'Aktivna' => 'success',
                                'Resurs nedostupan' => 'warning',
                                default => 'gray',
                            }
                    ),

                TextColumn::make('end_reason')
                    ->label('Razlog završetka')
                    ->formatStateUsing(
                        fn (?string $state): string =>
                            match ($state) {
                                'released' => 'Razduživanje',
                                'transfer' => 'Premještanje',
                                'location_completed' =>
                                    'Završetak lokacije',
                                'location_archived' =>
                                    'Arhiviranje lokacije',
                                'location_deactivated' =>
                                    'Deaktiviranje lokacije',
                                'location_deleted' =>
                                    'Brisanje lokacije',
                                'resource_deleted' =>
                                    'Brisanje matičnog zapisa',
                                default => $state ?? '—',
                            }
                    )
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('notes')
                    ->label('Napomena')
                    ->limit(70)
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('assignedBy.name')
                    ->label('Dodijelio')
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('endedBy.name')
                    ->label('Razdužio')
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

            ])

            /*
            |--------------------------------------------------------------------------
            | Filter aktivnih i povijesnih dodjela
            |--------------------------------------------------------------------------
            */

            ->filters([

                SelectFilter::make('assignment_status')
                    ->label('Status dodjele')
                    ->options([
                        'active' => 'Aktivne dodjele',
                        'history' =>
                            'Završene i nedostupne dodjele',
                        'all' => 'Sve dodjele',
                    ])
                    ->default('active')
                    ->query(
                        function (
                            Builder $query,
                            array $data
                        ): Builder {

                            $relation =
                                static::SOURCE_RELATION;

                            return match (
                                $data['value'] ?? null
                            ) {

                                'active' =>
                                    $query
                                        ->whereNull('ended_at')
                                        ->whereHas($relation),

                                'history' =>
                                    $query->where(
                                        function (
                                            Builder $query
                                        ) use ($relation): void {
                                            $query
                                                ->whereNotNull(
                                                    'ended_at'
                                                )
                                                ->orWhereDoesntHave(
                                                    $relation
                                                );
                                        }
                                    ),

                                default => $query,
                            };
                        }
                    ),
            ])

            /*
            |--------------------------------------------------------------------------
            | Dodjela resursa
            |--------------------------------------------------------------------------
            */

            ->headerActions([

                Action::make('assignResources')
                    ->label(static::ASSIGN_LABEL)
                    ->icon('heroicon-o-plus')
                    ->visible(
                        fn (): bool =>
                            $this->canManageAssignments()
                            && $this->location()
                                ->isAvailableForAssignments()
                    )
                    ->modalHeading(static::ASSIGN_LABEL)
                    ->modalSubmitActionLabel('Dodijeli')
                    ->schema([

                        Select::make('resources')
                            ->label(static::RESOURCE_LABEL)
                            ->options(
                                fn (): array =>
                                    $this->assignmentOptions()
                            )
                            ->multiple()
                            ->searchable()
                            ->required()
                            ->native(false)
                            ->helperText(
                                'Odaberite jedan ili više resursa iz postojeće evidencije.'
                            )
                            ->columnSpanFull(),

                        Textarea::make('notes')
                            ->label('Napomena')
                            ->maxLength(2000)
                            ->rows(3)
                            ->columnSpanFull(),

                    ])
                    ->action(
                        function (
                            array $data,
                            Action $action
                        ): void {

                            abort_unless(
                                $this->canManageAssignments(),
                                403
                            );

                            $this->executeAssignmentAction(
                                $action,
                                fn () =>
                                    app(
                                        WorkLocationAssignmentService::class
                                    )->assign(
                                        $this->location(),
                                        static::ASSIGNMENT_TYPE,
                                        $data['resources'] ?? [],
                                        $data['notes'] ?? null
                                    ),
                                'Resursi su uspješno dodijeljeni'
                            );
                        }
                    ),

            ])

            /*
            |--------------------------------------------------------------------------
            | Akcije pojedinačnih dodjela
            |--------------------------------------------------------------------------
            */

            ->recordActions([

                Action::make('releaseAssignment')
                    ->label('Razduži')
                    ->icon('heroicon-o-arrow-left-on-rectangle')
                    ->color('gray')
                    ->visible(
                        fn (Model $record): bool =>
                            $this->canChangeAssignment(
                                $record
                            )
                    )
                    ->requiresConfirmation()
                    ->modalHeading('Razduživanje resursa')
                    ->modalDescription(
                        'Dodjela će biti zaključena, a njezina povijest ostaje sačuvana.'
                    )
                    ->modalSubmitActionLabel('Razduži')
                    ->action(
                        function (
                            Model $record,
                            Action $action
                        ): void {

                            abort_unless(
                                $this->canChangeAssignment(
                                    $record
                                ),
                                403
                            );

                            $this->executeAssignmentAction(
                                $action,
                                fn () =>
                                    app(
                                        WorkLocationAssignmentService::class
                                    )->release(
                                        $this->location(),
                                        static::ASSIGNMENT_TYPE,
                                        (int) $record->getKey()
                                    ),
                                'Resurs je uspješno razdužen'
                            );
                        }
                    ),

                Action::make('transferMachine')
                    ->label('Premjesti')
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('warning')
                    ->visible(
                        fn (Model $record): bool =>
                            $this->supportsTransfer()
                            && $this->canChangeAssignment(
                                $record
                            )
                    )
                    ->modalHeading(
                        static::ASSIGNMENT_TYPE
                            === WorkLocationAssignmentService::MACHINES
                            ? 'Premještanje radne opreme'
                            : 'Premještanje resursa'
                    )
                    ->modalDescription(
                        'Prethodna dodjela bit će zaključena, a resurs dodijeljen novoj lokaciji. Povijest premještanja ostaje sačuvana.'
                    )
                    ->modalSubmitActionLabel(
                        'Potvrdi premještanje'
                    )
                    ->schema([

                        Select::make('destination_id')
                            ->label('Odredišna lokacija')
                            ->options(
                                fn (): array =>
                                    $this->destinationOptions()
                            )
                            ->required()
                            ->searchable()
                            ->native(false)
                            ->columnSpanFull(),

                        Textarea::make('notes')
                            ->label('Napomena')
                            ->maxLength(2000)
                            ->rows(3)
                            ->columnSpanFull(),

                    ])
                    ->action(
                        function (
                            Model $record,
                            array $data,
                            Action $action
                        ): void {

                            abort_unless(
                                $this->supportsTransfer()
                                && $this->canChangeAssignment(
                                    $record
                                ),
                                403
                            );
                            $destination =
                                WorkLocationResource::getEloquentQuery()
                                    ->where(
                                        'user_id',
                                        $this->location()->user_id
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

                            $this->executeAssignmentAction(
                                $action,
                                fn () =>
                                    app(
                                        WorkLocationAssignmentService::class
                                    )->transferResource(
                                        $destination,
                                        static::ASSIGNMENT_TYPE,
                                        (int) $record->{static::FOREIGN_KEY},
                                        (int) $record->getKey(),
                                        $data['notes'] ?? null
                                    ),
                                    static::ASSIGNMENT_TYPE
                                        === WorkLocationAssignmentService::MACHINES
                                        ? 'Radna oprema je uspješno premještena'
                                        : 'Resurs je uspješno premješten'
                            );
                        }
                    ),

            ])

            ->emptyStateHeading(
                'Nema evidentiranih dodjela'
            )

            ->emptyStateDescription(
                'Dodijelite resurse iz postojeće evidencije ili promijenite filter statusa za pregled povijesti.'
            );
    }
}
