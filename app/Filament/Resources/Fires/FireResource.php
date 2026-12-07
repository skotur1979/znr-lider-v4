<?php

namespace App\Filament\Resources\Fires;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Fires\Pages;
use App\Models\Fire;
use App\Services\StorageQuotaService;
use App\Support\ExpiryBadge;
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
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\MaxWidth;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class FireResource extends BaseResource
{
    protected static ?string $model = Fire::class;

    protected static bool $usesSoftDeletes = true;

    protected static bool $hasOwnership = true;

    protected static \BackedEnum|string|null $navigationIcon =
        Heroicon::OutlinedFire;

    protected static ?string $navigationLabel =
        'Vatrogasni aparati';

    protected static ?string $modelLabel =
        'Vatrogasni aparat';

    protected static ?string $pluralModelLabel =
        'Vatrogasni aparati';

    protected static \UnitEnum|string|null $navigationGroup =
        'Ispitivanja';

    protected static ?int $navigationSort = 2;

    protected static function getModuleKey(): ?string
    {
        return 'fires';
    }

    /**
     * Vlasnik organizacije za trenutačni Fire zapis.
     *
     * Organizacijski korisnik:
     * ownerId()
     *
     * Superadmin kod uređivanja:
     * user_id postojećeg vatrogasnog aparata.
     */
    protected static function formOwnerId(
        ?Fire $record = null
    ): ?int {
        $user = auth()->user();

        if (! $user) {
            return null;
        }

        if ($user->isSuperAdmin()) {
            return filled($record?->user_id)
                ? (int) $record->user_id
                : null;
        }

        $ownerId = static::ownerId();

        return $ownerId
            ? (int) $ownerId
            : null;
    }

    public static function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::Full;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Podaci o vatrogasnom aparatu')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Section::make('Osnovni podaci')
                            ->columns(2)
                            ->schema([
                                TextInput::make('place')
                                    ->label(
                                        'Mjesto gdje se aparat nalazi (obavezno)'
                                    )
                                    ->required()
                                    ->maxLength(255),

                                TextInput::make('type')
                                    ->label('Tip aparata')
                                    ->maxLength(255),

                                TextInput::make(
                                    'factory_number_year_of_production'
                                )
                                    ->label(
                                        'Tvornički broj/Godina proizvodnje'
                                    )
                                    ->maxLength(125)
                                    ->rule(
                                        function (?Fire $record) {
                                            return Rule::unique(
                                                'fires',
                                                'factory_number_year_of_production'
                                            )
                                                ->where(
                                                    function ($query) use (
                                                        $record
                                                    ) {
                                                        $ownerId =
                                                            static::formOwnerId(
                                                                $record
                                                            );

                                                        /*
                                                         * Unique provjera uvijek
                                                         * ostaje unutar organizacije
                                                         * vlasnika zapisa.
                                                         *
                                                         * Kod superadmin uređivanja
                                                         * koristi se user_id samog
                                                         * Fire zapisa.
                                                         */
                                                        if (! $ownerId) {
                                                            $query->whereRaw(
                                                                '1 = 0'
                                                            );

                                                            return;
                                                        }

                                                        $query
                                                            ->where(
                                                                'user_id',
                                                                $ownerId
                                                            )
                                                            ->whereNull(
                                                                'deleted_at'
                                                            );
                                                    }
                                                )
                                                ->ignore(
                                                    $record?->id
                                                );
                                        }
                                    )
                                    ->validationMessages([
                                        'unique' =>
                                            'Već postoji vatrogasni aparat s istim tvorničkim brojem / godinom proizvodnje.',
                                    ]),

                                TextInput::make(
                                    'serial_label_number'
                                )
                                    ->label(
                                        'Serijski broj evidencijske naljepnice'
                                    )
                                    ->maxLength(125)
                                    ->rule(
                                        function (?Fire $record) {
                                            return Rule::unique(
                                                'fires',
                                                'serial_label_number'
                                            )
                                                ->where(
                                                    function ($query) use (
                                                        $record
                                                    ) {
                                                        $ownerId =
                                                            static::formOwnerId(
                                                                $record
                                                            );

                                                        if (! $ownerId) {
                                                            $query->whereRaw(
                                                                '1 = 0'
                                                            );

                                                            return;
                                                        }

                                                        $query
                                                            ->where(
                                                                'user_id',
                                                                $ownerId
                                                            )
                                                            ->whereNull(
                                                                'deleted_at'
                                                            );
                                                    }
                                                )
                                                ->ignore(
                                                    $record?->id
                                                );
                                        }
                                    )
                                    ->validationMessages([
                                        'unique' =>
                                            'Već postoji vatrogasni aparat s istim serijskim brojem evidencijske naljepnice.',
                                    ]),
                            ]),

                        Section::make('Ispitivanje')
                            ->columns(2)
                            ->schema([
                                DatePicker::make(
                                    'examination_valid_from'
                                )
                                    ->label(
                                        'Datum periodičkog servisa (obavezno)'
                                    )
                                    ->required()
                                    ->displayFormat('d.m.Y.')
                                    ->native(false),

                                DatePicker::make(
                                    'examination_valid_until'
                                )
                                    ->label(
                                        'Vrijedi do (obavezno)'
                                    )
                                    ->required()
                                    ->displayFormat('d.m.Y.')
                                    ->native(false)
                                    ->rule(
                                        'after_or_equal:examination_valid_from'
                                    )
                                    ->validationMessages([
                                        'after_or_equal' =>
                                            'Datum do kada periodički servis vrijedi ne može biti prije datuma periodičkog servisa.',
                                    ]),

                                TextInput::make('service')
                                    ->label(
                                        'Naziv servisera koji je servisirao aparat'
                                    )
                                    ->maxLength(125),

                                DatePicker::make(
                                    'regular_examination_valid_from'
                                )
                                    ->label(
                                        'Datum redovnog pregleda (obavezno)'
                                    )
                                    ->helperText(
                                        'Obavezni redovni pregled najmanje jednom svaka 3 mjeseca.'
                                    )
                                    ->required()
                                    ->displayFormat('d.m.Y.')
                                    ->native(false),
                            ]),

                        Section::make('Ostalo')
                            ->columns(2)
                            ->schema([
                                TextInput::make('visible')
                                    ->label(
                                        'Uočljivost i dostupnost aparata'
                                    )
                                    ->maxLength(255),

                                TextInput::make('remark')
                                    ->label(
                                        'Uočeni nedostatci'
                                    )
                                    ->maxLength(1024),

                                TextInput::make('action')
                                    ->label(
                                        'Postupci otklanjanja'
                                    )
                                    ->maxLength(1024)
                                    ->columnSpanFull(),
                            ]),

                        Section::make('Prilozi')
                            ->columnSpan(1)
                            ->schema([
                                FileUpload::make('pdf')
                                    ->label(
                                        'Dodaj prilog (max. 10)'
                                    )
                                    ->disk('public')
                                    ->directory('fires')
                                    ->multiple()
                                    ->maxFiles(10)
                                    ->maxSize(30720)
                                    ->preserveFilenames()
                                    ->openable()
                                    ->downloadable()
                                    ->helperText(
                                        function (?Fire $record) {
                                            $ownerId =
                                                static::formOwnerId(
                                                    $record
                                                );

                                            if (! $ownerId) {
                                                return null;
                                            }

                                            return
                                                'Iskorištenost prostora organizacije: '
                                                . app(
                                                    StorageQuotaService::class
                                                )->usageText(
                                                    $ownerId
                                                );
                                        }
                                    )
                                    ->rules([
                                        function (?Fire $record) {
                                            return function (
                                                string $attribute,
                                                mixed $value,
                                                \Closure $fail
                                            ) use ($record): void {
                                                $ownerId =
                                                    static::formOwnerId(
                                                        $record
                                                    );

                                                if (! $ownerId) {
                                                    return;
                                                }

                                                if (
                                                    ! app(
                                                        StorageQuotaService::class
                                                    )->canUpload(
                                                        $value,
                                                        $ownerId
                                                    )
                                                ) {
                                                    $fail(
                                                        'Dosegnut je maksimalni prostor za pohranu dokumenata organizacije. '
                                                        . 'Obrišite nepotrebne priloge ili kontaktirajte administratora.'
                                                    );
                                                }
                                            };
                                        },
                                    ])
                                    ->acceptedFileTypes([
                                        'application/pdf',
                                        'application/msword',
                                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                        'application/vnd.ms-excel',
                                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                        'image/jpeg',
                                        'image/png',
                                        'image/gif',
                                        'image/webp',
                                        'application/zip',
                                        'application/x-rar-compressed',
                                    ]),
                            ]),
                    ]),
            ])
            ->columns(1);
    }

    public static function infolist(
        Schema $schema
    ): Schema {
        return $schema->components([
            Section::make(
                'Podatci o vatrogasnom aparatu'
            )
                ->components([
                    TextEntry::make('place')
                        ->label(
                            'Mjesto gdje se aparat nalazi'
                        ),

                    TextEntry::make('type')
                        ->label('Tip aparata'),

                    TextEntry::make(
                        'factory_number_year_of_production'
                    )
                        ->label(
                            'Tvornički broj/Godina proizvodnje'
                        ),

                    TextEntry::make(
                        'serial_label_number'
                    )
                        ->label(
                            'Serijski broj evidencijske naljepnice'
                        ),
                ])
                ->columns(2),

            Section::make(
                'Ispitivanje vatrogasnog aparata'
            )
                ->components([
                    TextEntry::make(
                        'examination_valid_from'
                    )
                        ->label(
                            'Datum periodičkog servisa'
                        )
                        ->date('d.m.Y.'),

                    TextEntry::make(
                        'examination_valid_until'
                    )
                        ->label('Vrijedi do')
                        ->date('d.m.Y.'),

                    TextEntry::make('service')
                        ->label('Naziv servisera'),

                    TextEntry::make(
                        'regular_examination_valid_from'
                    )
                        ->label(
                            'Datum redovnog pregleda'
                        )
                        ->date('d.m.Y.'),
                ])
                ->columns(2),

            Section::make('Ostalo')
                ->components([
                    TextEntry::make('visible')
                        ->label(
                            'Uočljivost i dostupnost aparata'
                        ),

                    TextEntry::make('remark')
                        ->label(
                            'Uočeni nedostatci'
                        ),

                    TextEntry::make('action')
                        ->label(
                            'Postupci otklanjanja'
                        ),
                ])
                ->columns(2),
        ]);
    }

    public static function table(
        Table $table
    ): Table {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('place')
                    ->label(
                        'Mjesto gdje se aparat nalazi'
                    )
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->toggleable(),

                static::userTableColumn(),

                TextColumn::make('type')
                    ->label('Tip aparata')
                    ->alignment(
                        Alignment::Center
                    )
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make(
                    'factory_number_year_of_production'
                )
                    ->label(
                        'Tvor.broj/Godina proizv.'
                    )
                    ->alignment(
                        Alignment::Center
                    )
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make(
                    'examination_valid_from'
                )
                    ->label('Datum ispitivanja')
                    ->alignment(
                        Alignment::Center
                    )
                    ->date('d.m.Y.')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make(
                    'examination_valid_until'
                )
                    ->label(
                        'Ispitivanje vrijedi do'
                    )
                    ->alignment(
                        Alignment::Center
                    )
                    ->date('d.m.Y.')
                    ->badge()
                    ->color(
                        fn ($state) =>
                            ExpiryBadge::color(
                                $state
                            )
                    )
                    ->icon(
                        fn ($state) =>
                            ExpiryBadge::icon(
                                $state
                            )
                    )
                    ->tooltip(
                        fn ($state) =>
                            ExpiryBadge::tooltip(
                                $state
                            )
                    )
                    ->sortable()
                    ->toggleable(),

                TextColumn::make(
                    'regular_examination_valid_from'
                )
                    ->label(
                        'Datum redovnog pregleda'
                    )
                    ->alignment(
                        Alignment::Center
                    )
                    ->date('d.m.Y.')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make(
                    'regular_examination_valid_until'
                )
                    ->label(
                        'Redovni pregled vrijedi do'
                    )
                    ->alignment(
                        Alignment::Center
                    )
                    ->date('d.m.Y.')
                    ->badge()
                    ->color(
                        fn ($state) =>
                            ExpiryBadge::color(
                                $state
                            )
                    )
                    ->icon(
                        fn ($state) =>
                            ExpiryBadge::icon(
                                $state
                            )
                    )
                    ->tooltip(
                        fn ($state) =>
                            ExpiryBadge::tooltip(
                                $state
                            )
                    )
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status zapisa')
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
                        ) {
                            $value =
                                $data['value']
                                ?? null;

                            return match (
                                $value
                            ) {
                                'trashed' =>
                                    $query->onlyTrashed(),

                                'all' =>
                                    $query->withTrashed(),

                                default =>
                                    $query->withoutTrashed(),
                            };
                        }
                    ),

                Filter::make(
                    'examination_validity_expired'
                )
                    ->label(
                        'Ispitivanje (isteklo)'
                    )
                    ->query(
                        fn (
                            Builder $query
                        ) =>
                            $query->whereDate(
                                'examination_valid_until',
                                '<',
                                Carbon::today()
                            )
                    ),

                Filter::make(
                    'examination_validity_expiring'
                )
                    ->label(
                        'Ispitivanje (uskoro ističe)'
                    )
                    ->query(
                        fn (
                            Builder $query
                        ) =>
                            $query
                                ->whereDate(
                                    'examination_valid_until',
                                    '>=',
                                    Carbon::today()
                                )
                                ->whereDate(
                                    'examination_valid_until',
                                    '<=',
                                    Carbon::today()
                                        ->addDays(
                                            30
                                        )
                                )
                    ),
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
                100,
                'all',
            ])
            ->actions([
                ActionGroup::make([
                    ViewAction::make()
                        ->label('Prikaži')
                        ->color('gray')
                        ->url(function ($record): string {
                            $parameters = [
                                'record' => $record,
                            ];

                            $pregled =
                                request()->query('pregled');

                            if (
                                in_array(
                                    $pregled,
                                    ['isteklo', 'uskoro'],
                                    true
                                )
                            ) {
                                $parameters['pregled'] =
                                    $pregled;
                            }

                            return static::getUrl(
                                'view',
                                $parameters
                            );
                        }),

                        Action::make('fire_qr')
                            ->label('QR kod')
                            ->icon(
                                'heroicon-o-qr-code'
                            )
                            ->color('success')
                            ->url(
                                fn (Fire $record): string =>
                                    route(
                                        'fire.qr.admin',
                                        [
                                            'fire' => $record,
                                        ]
                                    )
                            )
                            ->openUrlInNewTab()
                            ->visible(
                                fn (Fire $record): bool =>
                                    ! $record->trashed()
                            ),

                    EditAction::make()
                        ->label('Uredi')
                        ->visible(
                            fn (
                                Fire $record
                            ) =>
                                ! $record->trashed()
                        ),

                    DeleteAction::make()
                    ->label('Deaktiviraj')
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Deaktiviraj vatrogasni aparat'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš deaktivirati ovaj vatrogasni aparat? Zapis ćeš kasnije moći vratiti.'
                    )
                    ->modalSubmitActionLabel(
                        'Deaktiviraj'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (Fire $record): bool =>
                            ! $record->trashed()
                    ),

                RestoreAction::make()
                    ->label('Vrati')
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Vrati vatrogasni aparat'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš vratiti ovaj vatrogasni aparat?'
                    )
                    ->modalSubmitActionLabel(
                        'Vrati'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (Fire $record): bool =>
                            $record->trashed()
                    ),

                ForceDeleteAction::make()
                    ->label('Trajno obriši')
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Trajno obriši vatrogasni aparat'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš trajno obrisati ovaj vatrogasni aparat? Ova radnja se ne može poništiti.'
                    )
                    ->modalSubmitActionLabel(
                        'Trajno obriši'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (Fire $record): bool =>
                            $record->trashed()
                    ),
                ])
                    ->icon(
                        Heroicon::EllipsisVertical
                    )
                    ->label(''),
            ])
            ->bulkActions([
                BulkAction::make(
                    'extendRegularInspection'
                )
                    ->label(
                        'Produži pregled za 3 mj.'
                    )
                    ->icon(
                        Heroicon::CalendarDays
                    )
                    ->color('warning')
                    ->form([
                        DatePicker::make(
                            'regular_examination_valid_from'
                        )
                            ->label(
                                'Datum redovnog pregleda od kojeg se računa novi rok'
                            )
                            ->helperText(
                                'Novi rok će se računati: odabrani datum + 3 mjeseca.'
                            )
                            ->required()
                            ->displayFormat(
                                'd.m.Y.'
                            )
                            ->native(false),
                    ])
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Produži redovni pregled'
                    )
                    ->modalDescription(
                        'Odabranim vatrogasnim aparatima upisat će se novi datum redovnog pregleda.'
                    )
                    ->modalSubmitActionLabel(
                        'Produži'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->action(
                        function (
                            EloquentCollection $records,
                            array $data
                        ): void {
                            if (
                                ! static::allowsModulePermission(
                                    'update'
                                )
                            ) {
                                return;
                            }

                            foreach (
                                $records
                                as $record
                            ) {
                                if (
                                    $record->trashed()
                                ) {
                                    continue;
                                }

                                $record->update([
                                    'regular_examination_valid_from' =>
                                        $data[
                                            'regular_examination_valid_from'
                                        ],
                                ]);
                            }

                            Notification::make()
                                ->title(
                                    'Redovni pregled je produžen'
                                )
                                ->body(
                                    'Odabranim vatrogasnim aparatima ažuriran je datum redovnog pregleda.'
                                )
                                ->success()
                                ->send();
                        }
                    )
                    ->visible(
                        fn (
                            HasTable $livewire
                        ): bool =>
                            ! self::isOnlyTrashed(
                                $livewire
                            )
                    ),

                BulkAction::make(
                    'extendPeriodicInspection'
                )
                    ->label(
                        'Produži ispitivanje za 1 god.'
                    )
                    ->icon(
                        Heroicon::ArrowPath
                    )
                    ->color('success')
                    ->form([
                        DatePicker::make(
                            'examination_valid_from'
                        )
                            ->label(
                                'Datum periodičkog servisa / ispitivanja'
                            )
                            ->helperText(
                                'Polje "Vrijedi do" automatski će se postaviti na odabrani datum + 1 godina.'
                            )
                            ->required()
                            ->displayFormat(
                                'd.m.Y.'
                            )
                            ->native(false),
                    ])
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Produži periodički servis / ispitivanje'
                    )
                    ->modalDescription(
                        'Odabranim vatrogasnim aparatima upisat će se novi datum ispitivanja i rok vrijedi do.'
                    )
                    ->modalSubmitActionLabel(
                        'Produži'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->action(
                        function (
                            EloquentCollection $records,
                            array $data
                        ): void {
                            if (
                                ! static::allowsModulePermission(
                                    'update'
                                )
                            ) {
                                return;
                            }

                            $from =
                                Carbon::parse(
                                    $data[
                                        'examination_valid_from'
                                    ]
                                );

                            $until =
                                $from
                                    ->copy()
                                    ->addYearNoOverflow();

                            foreach (
                                $records
                                as $record
                            ) {
                                if (
                                    $record->trashed()
                                ) {
                                    continue;
                                }

                                $record->update([
                                    'examination_valid_from' =>
                                        $from->toDateString(),

                                    'examination_valid_until' =>
                                        $until->toDateString(),
                                ]);
                            }

                            Notification::make()
                                ->title(
                                    'Ispitivanje je produženo'
                                )
                                ->body(
                                    'Odabranim vatrogasnim aparatima ažuriran je datum ispitivanja i rok vrijedi do.'
                                )
                                ->success()
                                ->send();
                        }
                    )
                    ->visible(
                        fn (
                            HasTable $livewire
                        ): bool =>
                            ! self::isOnlyTrashed(
                                $livewire
                            )
                    ),

                DeleteBulkAction::make()
                    ->label('Deaktiviraj označeno')
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Deaktiviraj odabrane vatrogasne aparate'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš deaktivirati odabrane vatrogasne aparate? Zapise ćeš kasnije moći vratiti.'
                    )
                    ->modalSubmitActionLabel(
                        'Deaktiviraj'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (HasTable $livewire): bool =>
                            ! self::isOnlyTrashed(
                                $livewire
                            )
                    )
                    ->deselectRecordsAfterCompletion(),

                RestoreBulkAction::make()
                    ->label('Vrati označeno')
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Vrati odabrane vatrogasne aparate'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš vratiti odabrane vatrogasne aparate?'
                    )
                    ->modalSubmitActionLabel(
                        'Vrati'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->visible(
                        fn (HasTable $livewire): bool =>
                            self::isOnlyTrashed(
                                $livewire
                            )
                    )
                    ->deselectRecordsAfterCompletion(),

                BulkAction::make(
                    'copyAndCreateNew'
                )
                    ->label(
                        'Kopiraj i napravi novi'
                    )
                    ->icon(
                        Heroicon::DocumentDuplicate
                    )
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Kopiraj vatrogasni aparat'
                    )
                    ->modalDescription(
                        'Kopirat će se odabrani vatrogasni aparat i otvoriti novi zapis za uređivanje. Prilozi se neće kopirati.'
                    )
                    ->modalSubmitActionLabel(
                        'Kopiraj i otvori'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    )
                    ->action(
                        function (
                            EloquentCollection $records
                        ) {
                            if (! static::canCreate()) {
                                if (static::isSuperAdmin()) {
                                    Notification::make()
                                        ->title(
                                            'Superadmin ne kreira poslovne zapise'
                                        )
                                        ->body(
                                            'Vatrogasni aparat može kopirati i kreirati samo korisnik organizacije.'
                                        )
                                        ->warning()
                                        ->send();
                                } else {
                                    static::notifyMissingModulePermission();
                                }

                                return;
                            }

                            if (
                                $records->count()
                                !== 1
                            ) {
                                Notification::make()
                                    ->title(
                                        'Odaberi samo jedan vatrogasni aparat'
                                    )
                                    ->body(
                                        'Za kopiranje može biti označen samo jedan vatrogasni aparat.'
                                    )
                                    ->danger()
                                    ->send();

                                return;
                            }

                            /** @var Fire $record */
                            $record =
                                $records->first();
                                if ($record->trashed()) {

                            Notification::make()
                                ->title(
                                    'Zapis je deaktiviran'
                                )
                                ->body(
                                    'Deaktivirani vatrogasni aparat nije moguće kopirati. Prvo vratite zapis.'
                                )
                                ->warning()
                                ->send();

                            return;
                        }

                            $newRecord =
                                $record->replicate([
                                    'created_at',
                                    'updated_at',
                                    'deleted_at',
                                ]);
                                /*
                                * Novi aparat mora dobiti vlastite
                                * identifikacijske brojeve.
                                */
                                $newRecord->factory_number_year_of_production =
                                    null;

                                $newRecord->serial_label_number =
                                    null;

                                /*
                                * Prilozi se ne kopiraju.
                                */
                                $newRecord->pdf = [];

                            /*
                             * Novi zapis organizacijskog
                             * korisnika ostaje unutar iste
                             * organizacije.
                             */
                            $newRecord->user_id =
                                static::ownerId();

                            $newRecord->save();

                            Notification::make()
                                ->title(
                                    'Vatrogasni aparat je kopiran'
                                )
                                ->body(
                                    'Otvara se novi kopirani zapis za uređivanje.'
                                )
                                ->success()
                                ->send();

                            return redirect(
                                static::getUrl(
                                    'edit',
                                    [
                                        'record' =>
                                            $newRecord,
                                    ]
                                )
                            );
                        }
                    ),

                ForceDeleteBulkAction::make()
                    ->label('Trajno obriši označeno')
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Trajno obriši odabrane vatrogasne aparate'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš trajno obrisati odabrane vatrogasne aparate? Ova radnja se ne može poništiti.'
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
                        self::isOnlyTrashed(
                            $livewire
                        )
                )
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    private static function isOnlyTrashed(
        HasTable $livewire
    ): bool {
        $state =
            $livewire->getTableFilterState(
                'status'
            );

        $value =
            data_get(
                $state,
                'value'
            );

        return $value === 'trashed';
    }

    public static function getPages(): array
    {
        return [
            'index' =>
                Pages\ListFires::route('/'),

            'create' =>
                Pages\CreateFire::route(
                    '/create'
                ),

            'view' =>
                Pages\ViewFire::route(
                    '/{record}'
                ),

            'edit' =>
                Pages\EditFire::route(
                    '/{record}/edit'
                ),
        ];
    }
}
