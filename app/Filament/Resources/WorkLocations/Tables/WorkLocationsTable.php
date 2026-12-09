<?php

namespace App\Filament\Resources\WorkLocations\Tables;

use App\Models\WorkLocation;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Services\WorkLocationLifecycleService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class WorkLocationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->poll(null)

            ->defaultSort('name')

            ->columns([

                TextColumn::make('name')
                    ->label('Naziv lokacije')
                    ->weight('bold')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->toggleable(false),

                TextColumn::make('code')
                    ->label('Oznaka')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('type')
                    ->label('Vrsta')
                    ->badge()
                    ->formatStateUsing(
                        fn (string $state): string =>
                            WorkLocation::typeOptions()[$state]
                            ?? $state
                    )
                    ->color(
                        fn (string $state): string =>
                            match ($state) {
                                WorkLocation::TYPE_SITE =>
                                    'info',

                                WorkLocation::TYPE_WORKSITE =>
                                    'warning',

                                WorkLocation::TYPE_CONSTRUCTION_SITE =>
                                    'warning',

                                default => 'gray',
                            }
                    )
                    ->sortable()
                    ->toggleable(),

                 TextColumn::make('city')
                    ->label('Mjesto')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('address')
                    ->label('Adresa')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('responsible_name')
                    ->label('Odgovorna osoba')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('responsible_phone')
                    ->label('Telefon')
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('responsible_email')
                    ->label('E-mail')
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('start_date')
                    ->label('Datum početka')
                    ->date('d.m.Y.')
                    ->sortable()
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('planned_end_date')
                    ->label('Planirani završetak')
                    ->date('d.m.Y.')
                    ->sortable()
                    ->placeholder('—')
                    ->color(
                        function (WorkLocation $record): string {

                            if ($record->isPlannedEndOverdue()) {
                                return 'danger';
                            }

                            if (
                                $record->isTemporary()
                                && $record->isAvailableForAssignments()
                                && $record->planned_end_date
                                && $record->planned_end_date->lte(
                                    today()->addDays(30)
                                )
                            ) {
                                return 'warning';
                            }

                            return 'gray';
                        }
                    )
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('actual_end_date')
                    ->label('Stvarni završetak')
                    ->date('d.m.Y.')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(
                        fn (
                            string $state,
                            WorkLocation $record
                        ): string =>
                            $record->isArchived()
                                ? 'Arhivirana'
                                : (
                                    WorkLocation::statusOptions()[$state]
                                    ?? $state
                                )
                    )
                    ->color(
                        fn (
                            string $state,
                            WorkLocation $record
                        ): string =>
                            $record->isArchived()
                                ? 'gray'
                                : match ($state) {
                                    WorkLocation::STATUS_ACTIVE =>
                                        'success',

                                    WorkLocation::STATUS_INACTIVE =>
                                        'gray',

                                    WorkLocation::STATUS_COMPLETED =>
                                        'info',

                                    default => 'gray',
                                }
                    )
                    ->icon(
                        fn (WorkLocation $record): ?string =>
                            $record->isArchived()
                                ? 'heroicon-o-archive-box'
                                : null
                    )
                    ->tooltip(
                        fn (WorkLocation $record): ?string =>
                            $record->isArchived()
                                ? 'Izvorni status: '
                                    . (
                                        WorkLocation::statusOptions()[$record->status]
                                        ?? $record->status
                                    )
                                : null
                    )
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('archived_at')
                    ->label('Arhivirano')
                    ->dateTime('d.m.Y. H:i')
                    ->placeholder('—')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),
            ])

            /*
            |--------------------------------------------------------------------------
            | Filteri
            |--------------------------------------------------------------------------
            */

            ->filters([

                SelectFilter::make('type')
                    ->label('Vrsta lokacije')
                    ->options(
                        WorkLocation::typeOptions()
                    ),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options(
                        WorkLocation::statusOptions()
                    ),

                Filter::make('overdue')
                    ->label('Prekoračen planirani završetak')
                    ->query(
                        fn (Builder $query): Builder =>
                            $query
                                ->whereIn('type', [
                                    WorkLocation::TYPE_WORKSITE,
                                    WorkLocation::TYPE_CONSTRUCTION_SITE,
                                ])
                                ->where(
                                    'status',
                                    WorkLocation::STATUS_ACTIVE
                                )
                                ->whereNull('archived_at')
                                ->whereDate(
                                    'planned_end_date',
                                    '<',
                                    today()
                                )
                    ),

                Filter::make('archived')
                    ->label('Arhivirane lokacije')
                    ->query(
                        fn (Builder $query): Builder =>
                            $query->whereNotNull('archived_at')
                    ),
            ])

            /*
            |--------------------------------------------------------------------------
            | Akcije
            |--------------------------------------------------------------------------
            */

            ->recordActions([

                ViewAction::make()
                    ->label('Pregled'),

                EditAction::make()
                    ->label('Uredi'),

                Action::make('deleteWorkLocation')
                    ->label('Obriši')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(
                        fn (WorkLocation $record): bool =>
                            WorkLocationResource::canDelete($record)
                    )
                    ->requiresConfirmation()
                    ->modalHeading('Brisanje lokacije ili radilišta')
                    ->modalDescription(
                        'Brisanjem će lokacija biti uklonjena '
                        . 'iz evidencije. Sve aktivne dodjele '
                        . 'bit će automatski zaključene. '
                        . 'Zaposlenici, radna oprema i ostali '
                        . 'matični zapisi neće biti obrisani. '
                        . 'Povijest dodjela i prilozi ostaju '
                        . 'sačuvani u sustavu. '
                        . 'Ovu radnju nije moguće poništiti '
                        . 'kroz korisničko sučelje.'
                    )
                    ->modalSubmitActionLabel('Obriši lokaciju')
                    ->action(
                        function (
                            WorkLocation $record,
                            Action $action
                        ): void {

                            try {

                                $closedAssignments = app(
                                    WorkLocationLifecycleService::class
                                )->deleteLocation($record);

                            } catch (
                                ValidationException $exception
                            ) {

                                Notification::make()
                                    ->title('Brisanje nije izvršeno')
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
                                ->title('Lokacija je uspješno obrisana')
                                ->body(
                                    'Broj zaključenih dodjela: '
                                    . $closedAssignments
                                )
                                ->success()
                                ->send();
                        }
                    ),
            ])

            ->emptyStateHeading(
                'Nema evidentiranih lokacija'
            )

            ->emptyStateDescription(
                'Dodajte stalnu lokaciju, radilište ili gradilište ako želite povezivati postojeće evidencije s lokacijama.'
            );
    }
}
