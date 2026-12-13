<?php

namespace App\Filament\Resources\Incidents;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Incidents\Pages;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\Incident;
use App\Services\StorageQuotaService;
use App\Services\WorkLocationActivityLinkService;
use App\Support\SecureFilePreview;
use Illuminate\Support\Facades\Storage;
use Filament\Actions\ActionGroup;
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
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\MaxWidth;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

class IncidentResource extends BaseResource
{
    protected static ?string $model =
        Incident::class;

    protected static bool $usesSoftDeletes =
        true;

    protected static \BackedEnum|string|null $navigationIcon =
        Heroicon::OutlinedEye;

    protected static ?string $navigationLabel =
        'Incidenti - Ozljede';

    protected static ?string $modelLabel =
        'Incident';

    protected static ?string $pluralModelLabel =
        'Incidenti';

    protected static \UnitEnum|string|null $navigationGroup =
        'Upravljanje';

    protected static ?int $navigationSort =
        5;

    protected static function getModuleKey(): ?string
    {
        return 'incidents';
    }

    public static function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::Full;
    }

    protected static function incidentTypes(): array
    {
        return [
            'LTA' => 'LTA – Ozljeda na radu',
            'MTA' => 'MTA – Pružanje PP izvan tvrtke',
            'FAA' => 'FAA – Pružanje PP u tvrtki',
        ];
    }

    protected static function incidentTypeDescription(
        ?string $type
    ): ?string {
        return match ($type) {
            'LTA' => 'Ozljeda na radu',
            'MTA' => 'Pružanje PP izvan tvrtke',
            'FAA' => 'Pružanje PP u tvrtki',
            default => null,
        };
    }

    protected static function calculateWorkingDaysLost(
        string|\DateTimeInterface|null $start,
        string|\DateTimeInterface|null $end
    ): int {
        $startDate = static::parseIncidentDate(
            $start
        );

        $endDate = static::parseIncidentDate(
            $end
        );

        if (! $startDate || ! $endDate) {
            return 0;
        }

        if (
            $endDate->lessThanOrEqualTo(
                $startDate
            )
        ) {
            return 0;
        }

        /*
         * diffInWeekdays računa radne dane od datuma nastanka
         * do datuma povratka.
         *
         * Dan povratka nije izgubljeni radni dan,
         * zato se oduzima jedan dan.
         */
        return max(
            (int) $startDate->diffInWeekdays(
                $endDate
            ) - 1,
            0
        );
    }

    protected static function parseIncidentDate(
        string|\DateTimeInterface|null $value
    ): ?Carbon {
        if (blank($value)) {
            return null;
        }

        if (
            $value instanceof \DateTimeInterface
        ) {
            return Carbon::instance(
                $value
            )->startOfDay();
        }

        $value = trim(
            (string) $value
        );

        /*
         * Filament ili Eloquent ponekad mogu vratiti datum
         * zajedno s vremenom.
         */
        if (
            str_contains(
                $value,
                'T'
            )
        ) {
            try {
                return Carbon::parse(
                    $value
                )->startOfDay();
            } catch (\Throwable) {
                return null;
            }
        }

        if (
            str_contains(
                $value,
                ' '
            )
        ) {
            $value = explode(
                ' ',
                $value
            )[0];
        }

        $formats = [
            'Y-m-d',
            'd.m.Y.',
            'd.m.Y',
            'd/m/Y',
            'd-m-Y',
        ];

        foreach (
            $formats
            as $format
        ) {
            try {
                $date =
                    Carbon::createFromFormat(
                        '!' . $format,
                        $value
                    );

                if (
                    $date !== false
                ) {
                    return $date
                        ->startOfDay();
                }
            } catch (\Throwable) {
                // Pokušaj sljedeći format.
            }
        }

        return null;
    }

    public static function form(
        Schema $schema
    ): Schema {
        return $schema
            ->schema([
                Section::make(
                    'Podaci o incidentu'
                )
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Section::make(
                            'Osnovno'
                        )
                            ->columns(2)
                            ->schema([
                                TextInput::make(
                                    'location'
                                )
                                    ->label(
                                        'Lokacija (obavezno)'
                                    )
                                    ->required()
                                    ->maxLength(
                                        255
                                    ),

                                Select::make('work_location_id')
                                    ->label('Lokacija / radilište')
                                    ->options(
                                        fn (?Incident $record): array =>
                                            app(
                                                WorkLocationActivityLinkService::class
                                            )->options($record)
                                    )
                                    ->default(
                                        fn (\Livewire\Component $livewire): ?int =>
                                            $livewire instanceof Pages\CreateIncident
                                                ? $livewire->validatedWorkLocationId
                                                : null
                                    )
                                    ->searchable()
                                    ->preload()
                                    ->native(false)
                                    ->nullable()
                                    ->disabled(
                                        fn (\Livewire\Component $livewire): bool =>
                                            $livewire instanceof Pages\CreateIncident
                                            && $livewire->validatedWorkLocationId !== null
                                    )
                                    ->placeholder(
                                        'Odaberi lokaciju ili radilište'
                                    )
                                    ->visible(
                                        fn (?Incident $record): bool =>
                                            app(
                                                WorkLocationActivityLinkService::class
                                            )->canShowSelector($record)
                                    )
                                    ->helperText(
                                        'Neobavezno povezivanje incidenta s lokacijom ili radilištem.'
                                    ),

                                Select::make(
                                    'type_of_incident'
                                )
                                    ->label(
                                        'Vrsta incidenta (obavezno)'
                                    )
                                    ->options(
                                        static::incidentTypes()
                                    )
                                    ->required()
                                    ->reactive()
                                    ->afterStateUpdated(
                                        function (
                                            $state,
                                            callable $set
                                        ): void {
                                            if ($state !== 'LTA') {
                                                $set(
                                                    'date_of_return',
                                                    null
                                                );

                                                $set(
                                                    'working_days_lost',
                                                    null
                                                );
                                            }
                                        }
                                    ),

                                Select::make(
                                    'permanent_or_temporary'
                                )
                                    ->label(
                                        'Vrsta zaposlenja (obavezno)'
                                    )
                                    ->options([
                                        'Permanent' =>
                                            'Stalni',

                                        'Temporary' =>
                                            'Privremeni',
                                    ])
                                    ->required(),

                                DatePicker::make(
                                    'date_occurred'
                                )
                                    ->label(
                                        'Datum nastanka (obavezno)'
                                    )
                                    ->required()
                                    ->displayFormat(
                                        'd.m.Y.'
                                    )
                                    ->weekStartsOnMonday()
                                    ->timezone(
                                        'Europe/Zagreb'
                                    )
                                    ->reactive()
                                    ->afterStateUpdated(
                                        function (
                                            $state,
                                            callable $set,
                                            callable $get
                                        ): void {
                                            $set(
                                                'working_days_lost',
                                                static::calculateWorkingDaysLost(
                                                    $state,
                                                    $get(
                                                        'date_of_return'
                                                    )
                                                )
                                            );
                                        }
                                    ),

                                DatePicker::make(
                                    'date_of_return'
                                )
                                    ->label(
                                        'Datum povratka na posao'
                                    )
                                    ->displayFormat(
                                        'd.m.Y.'
                                    )
                                    ->weekStartsOnMonday()
                                    ->timezone(
                                        'Europe/Zagreb'
                                    )
                                    ->reactive()
                                    ->visible(
                                        fn (callable $get): bool =>
                                            $get('type_of_incident') === 'LTA'
                                    )
                                    ->dehydrated(
                                        fn (callable $get): bool =>
                                            $get('type_of_incident') === 'LTA'
                                    )
                                    ->after(
                                        'date_occurred'
                                    )
                                    ->afterStateUpdated(
                                        function (
                                            $state,
                                            callable $set,
                                            callable $get
                                        ): void {
                                            $set(
                                                'working_days_lost',
                                                static::calculateWorkingDaysLost(
                                                    $get(
                                                        'date_occurred'
                                                    ),
                                                    $state
                                                )
                                            );
                                        }
                                    ),

                                TextInput::make(
                                    'working_days_lost'
                                )
                                    ->label(
                                        'Izgubljeni radni dani'
                                    )
                                    ->numeric()
                                    ->minValue(0)
                                    ->readOnly()
                                    ->visible(
                                        fn (callable $get): bool =>
                                            $get('type_of_incident') === 'LTA'
                                    )
                                    ->dehydrated(
                                        fn (callable $get): bool =>
                                            $get('type_of_incident') === 'LTA'
                                    )
                                    ->dehydrateStateUsing(
                                        function (
                                            $state,
                                            callable $get
                                        ): int {
                                            return static::calculateWorkingDaysLost(
                                                $get(
                                                    'date_occurred'
                                                ),
                                                $get(
                                                    'date_of_return'
                                                )
                                            );
                                        }
                                    ),
                            ]),

                        Section::make(
                            'Detalji'
                        )
                            ->columns(2)
                            ->schema([
                                Textarea::make(
                                    'causes_of_injury'
                                )
                                    ->label(
                                        'Uzrok ozljede'
                                    )
                                    ->rows(2),

                                Textarea::make(
                                    'accident_injury_type'
                                )
                                    ->label(
                                        'Tip ozljede'
                                    )
                                    ->rows(2),

                                TextInput::make(
                                    'injured_body_part'
                                )
                                    ->label(
                                        'Ozlijeđeni dio tijela'
                                    )
                                    ->maxLength(
                                        255
                                    )
                                    ->columnSpanFull(),

                                TextInput::make(
                                    'other'
                                )
                                    ->label(
                                        'Napomena - Podaci o ozlijeđenom radniku'
                                    )
                                    ->columnSpanFull(),
                            ]),

                        Section::make(
                            'Prilozi'
                        )
                            ->columns(2)
                            ->columnSpanFull()
                            ->schema([
                                FileUpload::make(
                                    'image_path'
                                )
                                    ->label(
                                        'Slika'
                                    )
                                    ->image()
                                    ->disk(
                                        'local'
                                    )
                                    ->directory(
                                        'incidents'
                                    )
                                    ->visibility(
                                        'private'
                                    )
                                    ->preserveFilenames()
                                    ->openable()
                                    ->downloadable()
                                    ->maxSize(
                                        30720
                                    )
                                    ->helperText(
                                        function (
                                            $get,
                                            $record
                                        ) {
                                            $user =
                                                auth()
                                                    ->user();

                                            if (
                                                ! $user
                                            ) {
                                                return null;
                                            }

                                            $ownerId =
                                                $user
                                                    ->isSuperAdmin()
                                                    ? (
                                                        $record
                                                            ?->user_id
                                                        ?? $get(
                                                            'user_id'
                                                        )
                                                    )
                                                    : $user
                                                        ->ownerId();

                                            if (
                                                ! $ownerId
                                            ) {
                                                return null;
                                            }

                                            return
                                                'Iskorištenost prostora organizacije: '
                                                . app(
                                                    StorageQuotaService::class
                                                )->usageText(
                                                    (int) $ownerId
                                                );
                                        }
                                    )
                                    ->rules([
                                        function (
                                            $get,
                                            $record
                                        ) {
                                            return function (
                                                string $attribute,
                                                mixed $value,
                                                \Closure $fail
                                            ) use (
                                                $get,
                                                $record
                                            ) {
                                                $user =
                                                    auth()
                                                        ->user();

                                                if (
                                                    ! $user
                                                ) {
                                                    return;
                                                }

                                                $ownerId =
                                                    $user
                                                        ->isSuperAdmin()
                                                        ? (
                                                            $record
                                                                ?->user_id
                                                            ?? $get(
                                                                'user_id'
                                                            )
                                                        )
                                                        : $user
                                                            ->ownerId();

                                                if (
                                                    ! $ownerId
                                                ) {
                                                    return;
                                                }

                                                if (
                                                    ! app(
                                                        StorageQuotaService::class
                                                    )->canUpload(
                                                        $value,
                                                        (int) $ownerId
                                                    )
                                                ) {
                                                    $fail(
                                                        'Dosegnut je maksimalni prostor za pohranu dokumenata organizacije. '
                                                        . 'Obrišite nepotrebne priloge ili kontaktirajte administratora.'
                                                    );
                                                }
                                            };
                                        },
                                    ]),

                                FileUpload::make(
                                    'investigation_report'
                                )
                                    ->label(
                                        'Dodaj priloge (max. 5, do 30 MB po datoteci)'
                                    )
                                    ->disk(
                                        'local'
                                    )
                                    ->directory(
                                        'incidents'
                                    )
                                    ->visibility(
                                        'private'
                                    )
                                    ->multiple()
                                    ->maxFiles(
                                        5
                                    )
                                    ->maxSize(
                                        30720
                                    )
                                    ->preserveFilenames()
                                    ->openable()
                                    ->downloadable()
                                    ->helperText(
                                        function (
                                            $get,
                                            $record
                                        ) {
                                            $user =
                                                auth()
                                                    ->user();

                                            if (
                                                ! $user
                                            ) {
                                                return null;
                                            }

                                            $ownerId =
                                                $user
                                                    ->isSuperAdmin()
                                                    ? (
                                                        $record
                                                            ?->user_id
                                                        ?? $get(
                                                            'user_id'
                                                        )
                                                    )
                                                    : $user
                                                        ->ownerId();

                                            if (
                                                ! $ownerId
                                            ) {
                                                return null;
                                            }

                                            return
                                                'Iskorištenost prostora organizacije: '
                                                . app(
                                                    StorageQuotaService::class
                                                )->usageText(
                                                    (int) $ownerId
                                                );
                                        }
                                    )
                                    ->rules([
                                        function (
                                            $get,
                                            $record
                                        ) {
                                            return function (
                                                string $attribute,
                                                mixed $value,
                                                \Closure $fail
                                            ) use (
                                                $get,
                                                $record
                                            ) {
                                                $user =
                                                    auth()
                                                        ->user();

                                                if (
                                                    ! $user
                                                ) {
                                                    return;
                                                }

                                                $ownerId =
                                                    $user
                                                        ->isSuperAdmin()
                                                        ? (
                                                            $record
                                                                ?->user_id
                                                            ?? $get(
                                                                'user_id'
                                                            )
                                                        )
                                                        : $user
                                                            ->ownerId();

                                                if (
                                                    ! $ownerId
                                                ) {
                                                    return;
                                                }

                                                if (
                                                    ! app(
                                                        StorageQuotaService::class
                                                    )->canUpload(
                                                        $value,
                                                        (int) $ownerId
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
                                    ])
                                    ->reactive()
                                    ->afterStateUpdated(
                                        function (
                                            $state,
                                            callable $set
                                        ) {
                                            $maxTotalMB =
                                                150;

                                            $totalBytes =
                                                0;

                                            if (
                                                is_array(
                                                    $state
                                                )
                                            ) {
                                                foreach (
                                                    $state
                                                    as $file
                                                ) {
                                                    if (
                                                        $file
                                                        instanceof UploadedFile
                                                    ) {
                                                        $totalBytes +=
                                                            $file
                                                                ->getSize();
                                                    }
                                                }
                                            }

                                            if (
                                                $totalBytes
                                                > $maxTotalMB
                                                * 1024
                                                * 1024
                                            ) {
                                                $set(
                                                    'investigation_report',
                                                    []
                                                );

                                                Notification::make()
                                                    ->title(
                                                        "Ukupna veličina svih datoteka ne smije biti veća od {$maxTotalMB} MB."
                                                    )
                                                    ->danger()
                                                    ->persistent()
                                                    ->send();
                                            }
                                        }
                                    ),
                            ]),
                    ]),
            ])
            ->columns(1);
    }

    public static function table(
        Table $table
    ): Table {
        return $table
            ->columns([
                                TextColumn::make(
                    'location'
                )
                    ->label(
                        'Lokacija'
                    )
                    ->searchable()
                    ->sortable()
                    ->weight(
                        'bold'
                    )
                    ->wrap()
                    ->toggleable(),

                TextColumn::make('workLocation.name')
                    ->label('Lokacija / radilište')
                    ->getStateUsing(
                        function (Incident $record): ?string {

                            $location = $record->workLocation;

                            if (
                                ! $location
                                || (int) $location->user_id
                                    !== (int) $record->user_id
                                || ! WorkLocationResource::canView($location)
                            ) {
                                return null;
                            }

                            return $location->name;
                        }
                    )
                    ->visible(
                        fn (): bool =>
                            WorkLocationResource::canViewAny()
                    )
                    ->alignment(Alignment::Center)
                    ->placeholder('-')
                    ->wrap()
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                static::userTableColumn(),
                TextColumn::make(
                    'type_of_incident'
                )
                    ->label(
                        'Vrsta incidenta'
                    )
                    ->alignment(
                        Alignment::Center
                    )
                    ->weight(
                        'bold'
                    )
                    ->description(
                        fn (
                            Incident $record
                        ) =>
                            static::incidentTypeDescription(
                                $record
                                    ->type_of_incident
                            ),
                        position: 'below'
                    )
                    ->wrap()
                    ->toggleable(),

                TextColumn::make(
                    'date_occurred'
                )
                    ->label(
                        'Datum nastanka'
                    )
                    ->date(
                        'd.m.Y.'
                    )
                    ->sortable()
                    ->alignment(
                        Alignment::Center
                    )
                    ->toggleable(),

                TextColumn::make(
                    'working_days_lost'
                )
                    ->label(
                        'Izgubljeni radni dani'
                    )
                    ->sortable()
                    ->alignment(
                        Alignment::Center
                    )
                    ->toggleable(),

                TextColumn::make(
                    'injured_body_part'
                )
                    ->label(
                        'Ozlijeđeni dio tijela'
                    )
                    ->wrap()
                    ->alignment(
                        Alignment::Center
                    )
                    ->toggleable(),

                TextColumn::make(
                    'image_path'
                )
                    ->label(
                        'Slika'
                    )
                    ->html()
                    ->state(
                        function (
                            Incident $record
                        ): HtmlString {
                            if (
                                blank(
                                    $record->image_path
                                )
                            ) {
                                return new HtmlString(
                                    '<span style="color:#9ca3af;">—</span>'
                                );
                            }

                            $url =
                                SecureFilePreview::url(
                                    $record->image_path,
                                    30,
                                    'local'
                                );

                            if (blank($url)) {
                                return new HtmlString(
                                    '<span style="color:#9ca3af;">—</span>'
                                );
                            }

                            return new HtmlString(
                                '<a href="'
                                . e($url)
                                . '" target="_blank" rel="noopener noreferrer" title="Otvori sliku">'
                                . '<img src="'
                                . e($url)
                                . '" alt="Slika incidenta" style="width:36px;height:36px;border-radius:9999px;object-fit:cover;display:inline-block;" />'
                                . '</a>'
                            );
                        }
                    )
                    ->alignment(
                        Alignment::Center
                    )
                    ->toggleable(),

                TextColumn::make(
                    'other'
                )
                    ->label(
                        'Napomena'
                    )
                    ->wrap()
                    ->toggleable(
                        isToggledHiddenByDefault:
                            true
                    ),

                TextColumn::make(
                    'investigation_report'
                )
                    ->label(
                        'Izvještaji'
                    )
                    ->alignment(
                        Alignment::Center
                    )
                    ->html()
                    ->state(
                        function (
                            Incident $record
                        ): string {
                            if (
                                ! is_array(
                                    $record->investigation_report
                                )
                                || count(
                                    $record->investigation_report
                                ) === 0
                            ) {
                                return
                                    '<span style="color:#6b7280;">0</span>';
                            }

                            return collect(
                                $record->investigation_report
                            )
                                ->map(
                                    function (
                                        $file,
                                        $index
                                    ): string {
                                        if (
                                            ! is_string($file)
                                            || blank($file)
                                        ) {
                                            return '';
                                        }

                                        $path = ltrim(
                                            $file,
                                            '/'
                                        );

                                        /*
                                        * Novi Incident prilozi:
                                        * local/private
                                        *
                                        * Legacy prilozi:
                                        * public
                                        */
                                        if (
                                            Storage::disk('local')
                                                ->exists($path)
                                        ) {
                                            $disk = 'local';
                                        } elseif (
                                            Storage::disk('public')
                                                ->exists($path)
                                        ) {
                                            $disk = 'public';
                                        } else {
                                            return '';
                                        }

                                        $url =
                                            SecureFilePreview::url(
                                                $path,
                                                30,
                                                $disk
                                            );

                                        if (! $url) {
                                            return '';
                                        }

                                        $name =
                                            e(
                                                basename(
                                                    $path
                                                )
                                            );

                                        $number =
                                            $index + 1;

                                        return
                                            '<a href="'
                                            . e($url)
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
                            Incident $record
                        ): string {
                            if (
                                ! is_array(
                                    $record->investigation_report
                                )
                                || count(
                                    $record->investigation_report
                                ) === 0
                            ) {
                                return
                                    'Nema priloga';
                            }

                            return collect(
                                $record->investigation_report
                            )
                                ->filter(
                                    fn ($file) =>
                                        is_string($file)
                                        && filled($file)
                                )
                                ->map(
                                    fn (
                                        $file,
                                        $index
                                    ) =>
                                        (
                                            $index + 1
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
                SelectFilter::make('work_location_id')
                    ->label('Lokacija / radilište')
                    ->options(
                        fn (): array =>
                            app(
                                WorkLocationActivityLinkService::class
                            )->options(null, true)
                    )
                    ->visible(
                        fn (): bool =>
                            ! empty(
                                app(
                                    WorkLocationActivityLinkService::class
                                )->options(null, true)
                            )
                    )
                    ->searchable()
                    ->query(
                        fn (
                            Builder $query,
                            array $data
                        ): Builder =>
                            static::applyWorkLocationFilter(
                                $query,
                                $data['value'] ?? null
                            )
                    ),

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
                        ) {
                            $value =
                                $data['value']
                                ?? null;

                            return match (
                                $value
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
                    'type_of_incident'
                )
                    ->label(
                        'Vrsta incidenta'
                    )
                    ->placeholder(
                        'Sve'
                    )
                    ->options(
                        static::incidentTypes()
                    ),

                SelectFilter::make(
                    'godina_filter'
                )
                    ->label(
                        'Godina nastanka'
                    )
                    ->options(
                        fn () =>
                            static::getYearOptions()
                    )
                    ->default(
                        (string) now()->year
                    )
                    ->selectablePlaceholder(
                        true
                    )
                    ->placeholder(
                        'Sve'
                    )
                    ->query(
                        function (
                            Builder $query,
                            array $data
                        ) {
                            $value =
                                $data['value']
                                ?? null;

                            if (
                                filled($value)
                                && $value !== 'all'
                            ) {
                                $query
                                    ->whereYear(
                                        'date_occurred',
                                        $value
                                    );
                            }

                            return $query;
                        }
                    ),
            ])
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
                        ),

                    EditAction::make()
                        ->label(
                            'Uredi'
                        )
                        ->visible(
                            fn (
                                Incident $record
                            ) =>
                                ! $record
                                    ->trashed()
                        ),

                    DeleteAction::make()
                        ->label(
                            'Deaktiviraj'
                        )
                        ->requiresConfirmation()
                        ->visible(
                            fn (
                                Incident $record
                            ) =>
                                ! $record
                                    ->trashed()
                        ),

                    RestoreAction::make()
                        ->label(
                            'Vrati'
                        )
                        ->requiresConfirmation()
                        ->visible(
                            fn (
                                Incident $record
                            ) =>
                                $record
                                    ->trashed()
                        ),

                    ForceDeleteAction::make()
                        ->label(
                            'Trajno obriši'
                        )
                        ->requiresConfirmation()
                        ->visible(
                            fn (
                                Incident $record
                            ) =>
                                $record
                                    ->trashed()
                        ),
                ])
                    ->icon(
                        Heroicon::EllipsisVertical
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
                        'Deaktiviraj odabrano'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš to učiniti?'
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
                        ) =>
                            ! self::isOnlyTrashed(
                                $livewire
                            )
                    ),

                RestoreBulkAction::make()
                    ->label(
                        'Vrati označeno'
                    )
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Vrati odabrano'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš to učiniti?'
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
                        ) =>
                            self::isOnlyTrashed(
                                $livewire
                            )
                    ),

                ForceDeleteBulkAction::make()
                    ->label(
                        'Trajno obriši označeno'
                    )
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Trajno obriši odabrano'
                    )
                    ->modalDescription(
                        'Jesi li siguran/a da želiš to učiniti? Ova radnja se ne može poništiti.'
                    )
                    ->modalSubmitActionLabel(
                        'Trajno obriši'
                    )
                    ->modalCancelActionLabel(
                        'Odustani'
                    ),
            ]);
    }

    public static function applyWorkLocationFilter(
        Builder $query,
        mixed $locationId
    ): Builder {

        if (
            $locationId === null
            || $locationId === ''
        ) {
            return $query;
        }

        if (
            ! WorkLocationResource::canViewAny()
        ) {
            return $query->whereRaw('1 = 0');
        }

        $options = app(
            WorkLocationActivityLinkService::class
        )->options(null, true);

        if (
            (
                ! is_int($locationId)
                && ! is_string($locationId)
            )
            || ! array_key_exists(
                $locationId,
                $options
            )
        ) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where(
                'incidents.work_location_id',
                $locationId
            )
            ->whereHas(
                'workLocation',
                fn (Builder $locationQuery): Builder =>
                    $locationQuery
                        ->whereNull(
                            'work_locations.deleted_at'
                        )
                        ->whereColumn(
                            'work_locations.user_id',
                            'incidents.user_id'
                        )
            );
    }

    private static function isOnlyTrashed(
        HasTable $livewire
    ): bool {
        $state =
            $livewire
                ->getTableFilterState(
                    'status'
                );

        $value =
            data_get(
                $state,
                'value'
            );

        return $value ===
            'trashed';
    }

    protected static function getYearOptions(): array
    {
        $years =
            static::getEloquentQuery()
                ->selectRaw(
                    'YEAR(date_occurred) as year'
                )
                ->whereNotNull(
                    'date_occurred'
                )
                ->distinct()
                ->orderByDesc(
                    'year'
                )
                ->pluck(
                    'year',
                    'year'
                )
                ->toArray();

        $currentYear =
            (string) now()->year;

        $years[$currentYear] =
            $currentYear;

        krsort(
            $years
        );

        return [
            'all' => 'Sve godine',
        ] + $years;
    }

   public static function getPages(): array
    {
        return [
            'index' =>
                Pages\ListIncidents::route(
                    '/'
                ),

            'create' =>
                Pages\CreateIncident::route(
                    '/create'
                ),

            'reports' =>
                Pages\IncidentReports::route(
                    '/reports'
                ),

            'edit' =>
                Pages\EditIncident::route(
                    '/{record}/edit'
                ),

            'view' =>
                Pages\ViewIncident::route(
                    '/{record}'
                ),
        ];
    }
}