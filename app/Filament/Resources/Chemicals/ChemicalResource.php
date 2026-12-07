<?php

namespace App\Filament\Resources\Chemicals;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Chemicals\Pages;
use App\Filament\Resources\Chemicals\Schemas\ChemicalForm;
use App\Models\Chemical;
use App\Support\SecureFilePreview;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\MaxWidth;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use UnitEnum;

class ChemicalResource extends BaseResource
{
    protected static ?string $model =
        Chemical::class;

    protected static bool $hasOwnership =
        true;

    protected static bool $usesSoftDeletes =
        true;

    protected static BackedEnum|string|null $navigationIcon =
        'heroicon-o-beaker';

    protected static UnitEnum|string|null $navigationGroup =
        'Upravljanje';

    protected static ?string $navigationLabel =
        'Kemikalije';

    protected static ?string $modelLabel =
        'Kemikalija';

    protected static ?string $pluralModelLabel =
        'Kemikalije';

    protected static ?int $navigationSort =
        3;

    protected static ?string $recordTitleAttribute =
        'product_name';

    protected static function getModuleKey(): ?string
    {
        return 'chemicals';
    }

    public static function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::Full;
    }

    public static function form(
        Schema $schema
    ): Schema {
        return ChemicalForm::configure(
            $schema
        );
    }

    public static function table(
        Table $table
    ): Table {
        return $table
            ->columns([
                TextColumn::make(
                    'product_name'
                )
                    ->label(
                        'Ime proizvoda'
                    )
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->tooltip(
                        fn (
                            Chemical $record
                        ) =>
                            (string)
                            $record
                                ->product_name
                    )
                    ->toggleable(),

                static::userTableColumn(),

                TextColumn::make(
                    'cas_number'
                )
                    ->label('CAS')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->toggleable(),

                TextColumn::make(
                    'ufi_number'
                )
                    ->label('UFI')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->toggleable(),

                ViewColumn::make(
                    'hazard_pictograms'
                )
                    ->label(
                        'Piktogrami'
                    )
                    ->alignCenter()
                    ->view(
                        'filament.tables.columns.hazard-pictograms'
                    )
                    ->toggleable(),

                TextColumn::make(
                    'h_statements'
                )
                    ->label(
                        'H oznake'
                    )
                    ->alignCenter()
                    ->wrap()
                    ->formatStateUsing(
                        fn ($state) =>
                            is_array(
                                $state
                            )
                                ? implode(
                                    ', ',
                                    $state
                                )
                                : (string)
                                    $state
                    )
                    ->toggleable(),

                TextColumn::make(
                    'p_statements'
                )
                    ->label(
                        'P oznake'
                    )
                    ->alignCenter()
                    ->wrap()
                    ->formatStateUsing(
                        fn ($state) =>
                            is_array(
                                $state
                            )
                                ? implode(
                                    ', ',
                                    $state
                                )
                                : (string)
                                    $state
                    )
                    ->toggleable(),

                TextColumn::make(
                    'usage_location'
                )
                    ->label(
                        'Mjesto upotrebe'
                    )
                    ->alignCenter()
                    ->sortable()
                    ->wrap()
                    ->toggleable(),

                TextColumn::make(
                    'annual_quantity'
                )
                    ->label(
                        'Količina'
                    )
                    ->alignCenter()
                    ->sortable()
                    ->wrap()
                    ->toggleable(),

                TextColumn::make(
                    'gvi_kgvi'
                )
                    ->label(
                        'GVI / KGVI'
                    )
                    ->alignCenter()
                    ->wrap()
                    ->toggleable(
                        isToggledHiddenByDefault:
                            true
                    ),

                TextColumn::make(
                    'voc'
                )
                    ->label('VOC')
                    ->alignCenter()
                    ->wrap()
                    ->toggleable(
                        isToggledHiddenByDefault:
                            true
                    ),

                TextColumn::make(
                    'stl_hzjz'
                )
                    ->label(
                        'STL – HZJZ'
                    )
                    ->date(
                        'd.m.Y.'
                    )
                    ->sortable()
                    ->alignCenter()
                    ->toggleable(),

                TextColumn::make(
                    'attachments'
                )
                    ->label('Prilozi')
                    ->alignment(
                        Alignment::Center
                    )
                    ->html()
                    ->state(
                        function (
                            Chemical $record
                        ): string {
                            if (
                                ! is_array(
                                    $record
                                        ->attachments
                                )
                                || count(
                                    $record
                                        ->attachments
                                ) === 0
                            ) {
                                return
                                    '<span style="color:#6b7280;">0</span>';
                            }

                            return collect(
                                $record
                                    ->attachments
                            )
                                ->map(
                                    function (
                                        $file,
                                        $index
                                    ): string {
                                        if (
                                            ! is_string(
                                                $file
                                            )
                                            || blank(
                                                $file
                                            )
                                        ) {
                                            return '';
                                        }

                                        $url =
                                            SecureFilePreview::
                                                url(
                                                    $file,
                                                    30,
                                                    'local'
                                                );

                                        if (! $url) {
                                            return '';
                                        }

                                        $name =
                                            e(
                                                basename(
                                                    $file
                                                )
                                            );

                                        $number =
                                            $index
                                            + 1;

                                        return
                                            '<a href="'
                                            . e(
                                                $url
                                            )
                                            . '"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                title="'
                                            . $name
                                            . '"
                                                onclick="event.preventDefault(); event.stopPropagation(); event.stopImmediatePropagation(); window.open(this.href, \'_blank\'); return false;"
                                                style="
                                                    display:inline-flex;
                                                    align-items:center;
                                                    justify-content:center;
                                                    min-width:28px;
                                                    height:24px;
                                                    padding:0 8px;
                                                    margin:1px 2px;
                                                    border-radius:7px;
                                                    background:rgba(59,130,246,.15);
                                                    border:1px solid rgba(59,130,246,.35);
                                                    color:#93c5fd;
                                                    font-size:12px;
                                                    font-weight:700;
                                                    text-decoration:none;
                                                    cursor:pointer;
                                                "
                                            >📎 '
                                            . $number
                                            . '</a>';
                                    }
                                )
                                ->filter()
                                ->implode('');
                        }
                    )
                    ->tooltip(
                        function (
                            Chemical $record
                        ): string {
                            if (
                                ! is_array(
                                    $record
                                        ->attachments
                                )
                                || count(
                                    $record
                                        ->attachments
                                ) === 0
                            ) {
                                return
                                    'Nema priloga';
                            }

                            return collect(
                                $record
                                    ->attachments
                            )
                                ->filter(
                                    fn ($file) =>
                                        is_string(
                                            $file
                                        )
                                        && filled(
                                            $file
                                        )
                                )
                                ->map(
                                    fn (
                                        $file,
                                        $index
                                    ) =>
                                        (
                                            $index
                                            + 1
                                        )
                                        . '. '
                                        . basename(
                                            $file
                                        )
                                )
                                ->implode(
                                    "\n"
                                );
                        }
                    )
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make(
                    'status'
                )
                    ->label(
                        'Status zapisa'
                    )
                    ->placeholder(
                        'Odaberi status'
                    )
                    ->options([
                        'active' =>
                            'Aktivni zapisi',

                        'trashed' =>
                            'Deaktivirani zapisi',

                        'all' =>
                            'Svi zapisi',
                    ])
                    ->query(
                        function (
                            Builder $query,
                            array $data
                        ): Builder {
                            return match (
                                $data[
                                    'value'
                                ] ?? null
                            ) {
                                'trashed' =>
                                    $query
                                        ->onlyTrashed(),

                                'all' =>
                                    $query
                                        ->withTrashed(),

                                default =>
                                    $query
                                        ->withoutTrashed(),
                            };
                        }
                    ),

                SelectFilter::make(
                    'usage_location'
                )
                    ->label(
                        'Mjesto upotrebe'
                    )
                    ->options(
                        fn (): array =>
                            static::
                                getEloquentQuery()
                                ->whereNotNull(
                                    'usage_location'
                                )
                                ->where(
                                    'usage_location',
                                    '<>',
                                    ''
                                )
                                ->distinct()
                                ->orderBy(
                                    'usage_location'
                                )
                                ->pluck(
                                    'usage_location',
                                    'usage_location'
                                )
                                ->toArray()
                    )
                    ->searchable(),
                Filter::make('zakljucaj_filtre')
                    ->label('Zaključaj filtre')
                    ->indicator('Filtri zaključani')
                    ->query(fn (Builder $query): Builder => $query),
            ])
            ->persistFiltersInSession(function (HasTable $livewire): bool {
                if (request()->isMethod('GET')
                    && request()->hasAny(['pregled', 'filters', 'tableFilters'])) {
                    return false;
                }

                $stateKey = 'zakljucaj_filtre.isActive';

                $checked = data_get($livewire->tableFilters, $stateKey, false);
                $wasChecked = session()->get(
                    $livewire->getTableFiltersSessionKey() . '.' . $stateKey,
                    false,
                );

                return filter_var($checked, FILTER_VALIDATE_BOOLEAN)
                    || filter_var($wasChecked, FILTER_VALIDATE_BOOLEAN);
            })
            ->paginated([
                10,
                25,
                50,
                'all',
            ])
            ->actions([
                ActionGroup::make([
                    ViewAction::make()
                        ->label(
                            'Prikaži'
                        )
                        ->color('gray')
                        ->visible(
                            fn (
                                Chemical $record
                            ): bool =>
                                static::canView(
                                    $record
                                )
                        ),

                    Action::make(
                        'qrCode'
                    )
                        ->label(
                            'QR kod'
                        )
                        ->icon(
                            'heroicon-o-qr-code'
                        )
                        ->color(
                            'success'
                        )
                        ->visible(
                            fn (
                                Chemical $record
                            ): bool =>
                                ! $record
                                    ->trashed()
                                && $record
                                    ->user_id
                                    !== null
                                && static::
                                    allowsModulePermission(
                                        'view'
                                    )
                        )
                        ->url(
                            fn (
                                Chemical $record
                            ): string =>
                                route(
                                    'chemical.qr.admin',
                                    [
                                        'chemical' =>
                                            $record,
                                    ]
                                )
                        )
                        ->openUrlInNewTab(),

                    EditAction::make()
                        ->label('Uredi')
                        ->color(
                            'warning'
                        )
                        ->visible(
                            fn (
                                Chemical $record
                            ): bool =>
                                ! $record
                                    ->trashed()
                                && static::canEdit(
                                    $record
                                )
                        ),

                    DeleteAction::make()
                        ->label(
                            'Deaktiviraj'
                        )
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(
                            fn (
                                Chemical $record
                            ): bool =>
                                ! $record
                                    ->trashed()
                                && static::
                                    canDelete(
                                        $record
                                    )
                        )
                        ->before(
                            function (
                                $action
                            ): void {
                                if (
                                    ! static::
                                        ensureModulePermission(
                                            'delete'
                                        )
                                ) {
                                    $action
                                        ->halt();
                                }
                            }
                        ),

                    RestoreAction::make()
                        ->label('Vrati')
                        ->requiresConfirmation()
                        ->visible(
                            fn (
                                Chemical $record
                            ): bool =>
                                $record
                                    ->trashed()
                                && static::
                                    canRestore(
                                        $record
                                    )
                        )
                        ->before(
                            function (
                                $action
                            ): void {
                                if (
                                    ! static::
                                        ensureModulePermission(
                                            'delete'
                                        )
                                ) {
                                    $action
                                        ->halt();
                                }
                            }
                        ),

                    ForceDeleteAction::make()
                        ->label(
                            'Trajno obriši'
                        )
                        ->requiresConfirmation()
                        ->visible(
                            fn (
                                Chemical $record
                            ): bool =>
                                $record
                                    ->trashed()
                                && static::
                                    canForceDelete(
                                        $record
                                    )
                        )
                        ->before(
                            function (
                                $action
                            ): void {
                                if (
                                    ! static::
                                        ensureModulePermission(
                                            'delete'
                                        )
                                ) {
                                    $action
                                        ->halt();
                                }
                            }
                        ),
                ])
                    ->icon(
                        Heroicon::
                            EllipsisVertical
                    )
                    ->label(''),
            ])
            ->bulkActions([
                DeleteBulkAction::make()
                    ->label(
                        'Deaktiviraj označeno'
                    )
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Deaktiviraj odabrane kemikalije'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš deaktivirati odabrane zapise?'
                    )
                    ->modalSubmitActionLabel(
                        'Deaktiviraj'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (
                            HasTable $livewire
                        ): bool =>
                            ! static::
                                isOnlyTrashed(
                                    $livewire
                                )
                            && static::
                                canDeleteAny()
                    )
                    ->before(
                        function (
                            $action
                        ): void {
                            if (
                                ! static::
                                    ensureModulePermission(
                                        'delete'
                                    )
                            ) {
                                $action
                                    ->halt();
                            }
                        }
                    )
                    ->deselectRecordsAfterCompletion(),

                /*
                 * Namjerno zadržavamo postojeću
                 * mogućnost trajnog brisanja
                 * aktivnih označenih zapisa.
                 */
                BulkAction::make(
                    'delete_selected_permanently'
                )
                    ->label(
                        'Trajno obriši označeno'
                    )
                    ->icon(
                        Heroicon::Trash
                    )
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Trajno obriši odabrane kemikalije'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš trajno obrisati odabrane kemikalije? Ova radnja se ne može poništiti.'
                    )
                    ->modalSubmitActionLabel(
                        'Trajno obriši'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (
                            HasTable $livewire
                        ): bool =>
                            ! static::
                                isOnlyTrashed(
                                    $livewire
                                )
                            && static::
                                canForceDeleteAny()
                    )
                    ->action(
                        function (
                            EloquentCollection $records
                        ): void {
                            if (
                                ! static::
                                    ensureModulePermission(
                                        'delete'
                                    )
                            ) {
                                return;
                            }

                            $records->each(
                                function (
                                    Chemical $record
                                ): void {
                                    if (
                                        ! static::
                                            canForceDelete(
                                                $record
                                            )
                                    ) {
                                        return;
                                    }

                                    $record
                                        ->forceDelete();
                                }
                            );
                        }
                    )
                    ->deselectRecordsAfterCompletion(),

                RestoreBulkAction::make()
                    ->label(
                        'Vrati označeno'
                    )
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Vrati odabrane kemikalije'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš vratiti odabrane zapise?'
                    )
                    ->modalSubmitActionLabel(
                        'Vrati'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (
                            HasTable $livewire
                        ): bool =>
                            static::
                                isOnlyTrashed(
                                    $livewire
                                )
                            && static::
                                canRestoreAny()
                    )
                    ->before(
                        function (
                            $action
                        ): void {
                            if (
                                ! static::
                                    ensureModulePermission(
                                        'delete'
                                    )
                            ) {
                                $action
                                    ->halt();
                            }
                        }
                    )
                    ->deselectRecordsAfterCompletion(),

                ForceDeleteBulkAction::make()
                    ->label(
                        'Trajno obriši označeno'
                    )
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Trajno obriši odabrane kemikalije'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš trajno obrisati odabrane kemikalije? Ova radnja se ne može poništiti.'
                    )
                    ->modalSubmitActionLabel(
                        'Trajno obriši'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (
                            HasTable $livewire
                        ): bool =>
                            static::
                                isOnlyTrashed(
                                    $livewire
                                )
                            && static::
                                canForceDeleteAny()
                    )
                    ->before(
                        function (
                            $action
                        ): void {
                            if (
                                ! static::
                                    ensureModulePermission(
                                        'delete'
                                    )
                            ) {
                                $action
                                    ->halt();
                            }
                        }
                    )
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    private static function isOnlyTrashed(
        HasTable $livewire
    ): bool {
        $state =
            $livewire
                ->getTableFilterState(
                    'status'
                );

        return data_get(
            $state,
            'value'
        ) === 'trashed';
    }

    public static function getPages(): array
    {
        return [
            'index' =>
                Pages\ListChemicals::
                    route('/'),

            'create' =>
                Pages\CreateChemical::
                    route(
                        '/create'
                    ),

            'view' =>
                Pages\ViewChemical::
                    route(
                        '/{record}'
                    ),

            'edit' =>
                Pages\EditChemical::
                    route(
                        '/{record}/edit'
                    ),
        ];
    }
}
