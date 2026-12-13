<?php

namespace App\Filament\Resources\Observations;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Observations\Pages;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Services\WorkLocationActivityLinkService;
use App\Mail\ObservationNotificationMail;
use Illuminate\Support\Facades\Storage;
use App\Models\ActivityLog;
use App\Support\ObservationOptions;
use App\Support\ObservationPhotoStorage;
use Filament\Forms\Components\Placeholder;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Auth;
use App\Models\Employee;
use App\Models\Observation;
use App\Models\User;
use App\Services\StorageQuotaService;
use Filament\Actions\Action;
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
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use App\Support\ExpiryBadge;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\MaxWidth;

class ObservationResource extends BaseResource
{
    protected static ?string $model = Observation::class;

    protected static bool $usesSoftDeletes = true;

    protected static \BackedEnum|string|null $navigationIcon = Heroicon::OutlinedExclamationCircle;

    protected static ?string $navigationLabel = 'Zapažanja';
    protected static ?string $modelLabel = 'Zapažanje';
    protected static ?string $pluralModelLabel = 'Zapažanja';

    protected static \UnitEnum|string|null $navigationGroup = 'Upravljanje';
    protected static ?int $navigationSort = 4;

    protected static function getModuleKey(): ?string
    {
        return 'observations';
    }

    /*
    |--------------------------------------------------------------------------
    | AUTORIZACIJA POSLOVNIH ZAPISA
    |--------------------------------------------------------------------------
    |
    | Zapažanja pripadaju organizaciji.
    |
    | Superadmin:
    | - može pregledavati sve postojeće zapise
    | - može uređivati postojeće zapise
    | - može deaktivirati, vratiti i trajno brisati
    | - ne može kreirati novo zapažanje u ime organizacije
    |
    | Organizacijski korisnici:
    | - rade samo nad zapisima svoje organizacije
    | - poštuju granularne module permissions
    |
    */

    public static function canCreate(): bool
    {
        return parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        if (static::isSuperAdmin()) {
            return true;
        }

        return parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        if (static::isSuperAdmin()) {
            return true;
        }

        return parent::canDelete($record);
    }

    public static function canRestore(Model $record): bool
    {
        if (static::isSuperAdmin()) {
            return true;
        }

        return parent::canRestore($record);
    }

    public static function canForceDelete(Model $record): bool
    {
        if (static::isSuperAdmin()) {
            return true;
        }

        return parent::canForceDelete($record);
    }

    public static function getMaxContentWidth(): MaxWidth|string|null
{
    return MaxWidth::Full;
}

   protected static function observationTypeOptions(): array
    {
        return ObservationOptions::types();
    }

    protected static function observationTypeLabel(?string $state): ?string
    {
        return match ($state) {
            'Near Miss' => 'NM - Skoro nezgoda',
            'Negative Observation' => 'Negativno zapažanje',
            'Positive Observation' => 'Pozitivno zapažanje',
            default => $state,
        };
    }

    protected static function priorityOptions(): array
    {
        return ObservationOptions::priorities();
    }

    protected static function priorityColor(?string $state): string
{
    return match ($state) {
        'low' => 'gray',
        'medium' => 'info',
        'high' => 'warning',
        'critical' => 'danger',
        default => 'gray',
    };
}

protected static function priorityIcon(?string $state): ?string
{
    return match ($state) {
        'low' => 'heroicon-o-minus-circle',
        'medium' => 'heroicon-o-exclamation-circle',
        'high' => 'heroicon-o-exclamation-triangle',
        'critical' => 'heroicon-o-fire',
        default => null,
    };
}

    protected static function statusOptions(): array
    {
        return ObservationOptions::statuses();
    }

    protected static function statusColor(?string $state): string
    {
        return match ($state) {
            'Not started' => 'danger',
            'In progress' => 'warning',
            'Complete' => 'success',
            default => 'gray',
        };
    }

    protected static function potentialIncidentTypes(): array
    {
        return ObservationOptions::hazards();
    }

    protected static function responsiblePersonOptions(): array
    {
        return Employee::query()
            ->when(
                ! auth()->user()?->isSuperAdmin(),
                fn ($query) => $query->where('user_id', auth()->user()?->ownerId())
            )
            ->orderBy('name')
            ->pluck('name')
            ->unique()
            ->values()
            ->all();
    }

    protected static function responsibleUserOptions(
        ?Observation $record = null
    ): array {
        $authUser = Auth::user();

        /*
        * Kod uređivanja koristimo organizaciju
        * kojoj zapis pripada.
        */
        $ownerId =
            $record?->user?->ownerId()
            ?? $record?->user_id;

        /*
        * Kod kreiranja koristimo organizaciju
        * prijavljenog korisnika.
        */
        if (
            ! $ownerId
            && $authUser
            && ! $authUser->isSuperAdmin()
        ) {
            $ownerId =
                $authUser->ownerId();
        }

        if (! $ownerId) {
            return [];
        }

        return User::query()
            ->where(
                'is_active',
                true
            )
            ->whereIn(
                'role',
                [
                    'org_admin',
                    'org_user',
                ]
            )
            ->where(
                function (
                    Builder $query
                ) use ($ownerId): void {
                    $query
                        ->where(
                            'id',
                            $ownerId
                        )
                        ->orWhere(
                            'parent_user_id',
                            $ownerId
                        );
                }
            )
            ->orderBy('name')
            ->get()
            ->filter(
                fn (User $user): bool =>
                    $user
                        ->canViewModuleRecords(
                            'observations'
                        )
            )
            ->mapWithKeys(
                fn (User $user): array => [
                    $user->id =>
                        $user->name
                        . ' — '
                        . $user->email,
                ]
            )
            ->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Hidden::make('user_id')
                    ->default(
                        fn () =>
                            static::defaultUserId()
                    )
                    ->dehydrated(),

                Tabs::make('ObservationTabs')
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Zapažanje')
                            ->schema([

                                /*
                                |--------------------------------------------------------------------------
                                | GORNJI DIO
                                |--------------------------------------------------------------------------
                                */

                                Grid::make(2)
                                    ->schema([

                                        /*
                                        |--------------------------------------------------------------------------
                                        | OSNOVNI PODATCI
                                        |--------------------------------------------------------------------------
                                        */

                                        Section::make(
                                            'Osnovni podatci'
                                        )
                                            ->columns(2)
                                            ->schema([

                                                DatePicker::make(
                                                    'incident_date'
                                                )
                                                    ->label('Datum')
                                                    ->required()
                                                    ->displayFormat(
                                                        'd.m.Y.'
                                                    )
                                                    ->weekStartsOnMonday()
                                                    ->timezone(
                                                        'Europe/Zagreb'
                                                    ),

                                                Select::make(
                                                    'observation_type'
                                                )
                                                    ->label(
                                                        'Vrsta zapažanja'
                                                    )
                                                    ->options(
                                                        static::observationTypeOptions()
                                                    )
                                                    ->required()
                                                    ->live()
                                                    ->afterStateUpdated(
                                                        function (
                                                            $state,
                                                            callable $get,
                                                            Set $set
                                                        ): void {

                                                            /*
                                                            * Kod pozitivnog
                                                            * odmah čistimo
                                                            * workflow polja
                                                            * u formi.
                                                            */
                                                            if (
                                                                $state
                                                                ===
                                                                'Positive Observation'
                                                            ) {
                                                                $set(
                                                                    'priority',
                                                                    null
                                                                );

                                                                $set(
                                                                    'potential_incident_type',
                                                                    null
                                                                );

                                                                $set(
                                                                    'responsible',
                                                                    null
                                                                );

                                                                $set(
                                                                    'responsible_user_id',
                                                                    null
                                                                );

                                                                $set(
                                                                    'target_date',
                                                                    null
                                                                );

                                                                $set(
                                                                    'status',
                                                                    'Complete'
                                                                );

                                                                $set(
                                                                    'completed_at',
                                                                    null
                                                                );

                                                                $set(
                                                                    'comments',
                                                                    null
                                                                );

                                                                return;
                                                            }

                                                            /*
                                                            * Ako korisnik iz
                                                            * pozitivnog prijeđe
                                                            * ponovno na negativno
                                                            * ili Near Miss,
                                                            * vratimo razumne
                                                            * početne vrijednosti.
                                                            */
                                                            if (
                                                                blank(
                                                                    $get(
                                                                        'priority'
                                                                    )
                                                                )
                                                            ) {
                                                                $set(
                                                                    'priority',
                                                                    'medium'
                                                                );
                                                            }

                                                            if (
                                                                blank(
                                                                    $get(
                                                                        'status'
                                                                    )
                                                                )
                                                                ||
                                                                $get(
                                                                    'status'
                                                                )
                                                                === 'Complete'
                                                            ) {
                                                                $set(
                                                                    'status',
                                                                    'Not started'
                                                                );

                                                                $set(
                                                                    'completed_at',
                                                                    null
                                                                );
                                                            }
                                                        }
                                                    ),

                                                Select::make(
                                                    'priority'
                                                )
                                                    ->label(
                                                        'Prioritet'
                                                    )
                                                    ->options(
                                                        static::priorityOptions()
                                                    )
                                                    ->default(
                                                        'medium'
                                                    )
                                                    ->required(
                                                        fn (
                                                            callable $get
                                                        ): bool =>
                                                            $get(
                                                                'observation_type'
                                                            )
                                                            !==
                                                            'Positive Observation'
                                                    )
                                                    ->visible(
                                                        fn (
                                                            callable $get
                                                        ): bool =>
                                                            $get(
                                                                'observation_type'
                                                            )
                                                            !==
                                                            'Positive Observation'
                                                    )
                                                    ->native(false)
                                                    ->helperText(
                                                        'Kritično označi samo za zapažanja koja zahtijevaju hitnu reakciju.'
                                                    )
                                                    ->extraAttributes(
                                                        fn (
                                                            $state
                                                        ) => [
                                                            'style' =>
                                                                match (
                                                                    $state
                                                                ) {
                                                                    'critical' =>
                                                                        'border:2px solid #ef4444; box-shadow:0 0 0 3px rgba(239,68,68,.20); border-radius:10px;',

                                                                    'high' =>
                                                                        'border:2px solid #f59e0b; box-shadow:0 0 0 3px rgba(245,158,11,.18); border-radius:10px;',

                                                                    'medium' =>
                                                                        'border:2px solid #0ea5e9; box-shadow:0 0 0 3px rgba(14,165,233,.14); border-radius:10px;',

                                                                    'low' =>
                                                                        'border:2px solid #6b7280; border-radius:10px;',

                                                                    default =>
                                                                        '',
                                                                },
                                                        ]
                                                    ),

                                                TextInput::make(
                                                    'location'
                                                )
                                                    ->label(
                                                        'Lokacija'
                                                    )
                                                    ->required()
                                                    ->maxLength(
                                                        255
                                                    ),

                                                Select::make(
                                                    'work_location_id'
                                                )
                                                    ->label(
                                                        'Lokacija / radilište'
                                                    )
                                                    ->options(
                                                        fn (
                                                            ?Observation $record
                                                        ): array =>
                                                            app(
                                                                WorkLocationActivityLinkService::class
                                                            )->options($record)
                                                    )
                                                    ->searchable()
                                                    ->preload()
                                                    ->native(false)
                                                    ->nullable()
                                                    ->disabled(
                                                        fn (
                                                            \Livewire\Component $livewire
                                                        ): bool =>
                                                            $livewire instanceof Pages\CreateObservation
                                                            && (
                                                                $livewire->validatedWorkLocationId !== null
                                                                || $livewire->validatedInspectionFindingId !== null
                                                            )
                                                    )
                                                    ->placeholder(
                                                        'Odaberi lokaciju ili radilište'
                                                    )
                                                    ->visible(
                                                        fn (
                                                            ?Observation $record
                                                        ): bool =>
                                                            app(
                                                                WorkLocationActivityLinkService::class
                                                            )->canShowSelector($record)
                                                    )
                                                    ->helperText(
                                                        'Opcionalno povezivanje zapažanja s evidentiranom lokacijom, radilištem ili gradilištem.'
                                                    )
                                                    ->columnSpanFull(),

                                                TextInput::make(
                                                    'potential_incident_type'
                                                )
                                                    ->label(
                                                        'Vrsta opasnosti'
                                                    )
                                                    ->datalist(
                                                        static::potentialIncidentTypes()
                                                    )
                                                    ->required(
                                                        fn (
                                                            callable $get
                                                        ): bool =>
                                                            $get(
                                                                'observation_type'
                                                            )
                                                            !==
                                                            'Positive Observation'
                                                    )
                                                    ->visible(
                                                        fn (
                                                            callable $get
                                                        ): bool =>
                                                            $get(
                                                                'observation_type'
                                                            )
                                                            !==
                                                            'Positive Observation'
                                                    )
                                                    ->maxLength(
                                                        255
                                                    )
                                                    ->columnSpanFull(),

                                                Placeholder::make(
                                                    'positive_info'
                                                )
                                                    ->label('')
                                                    ->content(
                                                        '✓ Za pozitivno zapažanje nije potrebno unositi prioritet, vrstu opasnosti, odgovornu osobu niti rok.'
                                                    )
                                                    ->visible(
                                                        fn (
                                                            callable $get
                                                        ): bool =>
                                                            $get(
                                                                'observation_type'
                                                            )
                                                            ===
                                                            'Positive Observation'
                                                    )
                                                    ->columnSpanFull(),
                                            ]),

                                        /*
                                        |--------------------------------------------------------------------------
                                        | IZVOR I OBAVIJESTI
                                        |--------------------------------------------------------------------------
                                        |
                                        | Ovo ostaje dostupno za SVE vrste
                                        | zapažanja.
                                        |
                                        */

                                        Section::make(
                                            'Izvor i obavijesti'
                                        )
                                            ->columns(2)
                                            ->schema([

                                                Placeholder::make(
                                                    'public_source_info'
                                                )
                                                    ->label(
                                                        'Izvor prijave'
                                                    )
                                                    ->content(
                                                        function (
                                                            ?Observation $record
                                                        ): string {

                                                            if (
                                                                $record?->source
                                                                ===
                                                                'qr_public'
                                                            ) {
                                                                return
                                                                    'QR prijava';
                                                            }

                                                            if (
                                                                filled(
                                                                    request()
                                                                        ->query(
                                                                            'qr_problem_token'
                                                                        )
                                                                )
                                                            ) {
                                                                return
                                                                    'QR prijava';
                                                            }

                                                            return
                                                                'Interni unos';
                                                        }
                                                    ),

                                                TextInput::make(
                                                    'reporter_contact'
                                                )
                                                    ->label(
                                                        'Kontakt / ime prijavitelja'
                                                    )
                                                    ->maxLength(
                                                        255
                                                    )
                                                    ->placeholder(
                                                        'Nije navedeno'
                                                    )
                                                    ->helperText(
                                                        'Opcionalno – upiši kontakt ili ime prijavitelja ako je poznato.'
                                                    ),

                                                TagsInput::make(
                                                    'notification_emails'
                                                )
                                                    ->label(
                                                        'E-mail primatelji'
                                                    )
                                                    ->placeholder(
                                                        'Upiši e-mail i pritisni Enter'
                                                    )
                                                    ->helperText(
                                                        'Možeš upisati više adresa za obavijest o zapažanju.'
                                                    )
                                                    ->columnSpanFull(),
                                            ]),
                                    ]),

                                /*
                                |--------------------------------------------------------------------------
                                | ODGOVORNOST I ROK
                                |--------------------------------------------------------------------------
                                |
                                | Pozitivno zapažanje nema korektivnu radnju.
                                |
                                */

                                Section::make(
                                    'Odgovornost i rok'
                                )
                                    ->columns(2)
                                    ->visible(
                                        fn (
                                            callable $get
                                        ): bool =>
                                            $get(
                                                'observation_type'
                                            )
                                            !==
                                            'Positive Observation'
                                    )
                                    ->schema([

                                        TextInput::make(
                                            'responsible'
                                        )
                                            ->label(
                                                'Odgovorna osoba'
                                            )
                                            ->datalist(
                                                fn () =>
                                                    static::responsiblePersonOptions()
                                            )
                                            ->placeholder(
                                                'Upiši ime'
                                            )
                                            ->maxLength(
                                                255
                                            ),

                                        Select::make(
                                            'responsible_user_id'
                                        )
                                            ->label(
                                                'Dodijeli korisniku aplikacije'
                                            )
                                            ->options(
                                                fn (
                                                    ?Observation $record
                                                ): array =>
                                                    static::responsibleUserOptions(
                                                        $record
                                                    )
                                            )
                                            ->searchable()
                                            ->preload()
                                            ->native(false)
                                            ->live()
                                            ->afterStateUpdated(
                                                function (
                                                    $state,
                                                    Set $set
                                                ): void {

                                                    if (
                                                        ! filled(
                                                            $state
                                                        )
                                                    ) {
                                                        return;
                                                    }

                                                    $user =
                                                        User::query()
                                                            ->find(
                                                                $state
                                                            );

                                                    if (
                                                        $user
                                                    ) {
                                                        $set(
                                                            'responsible',
                                                            $user->name
                                                        );
                                                    }
                                                }
                                            )
                                            ->helperText(
                                                'Ako odgovorna osoba ima ZNR LIDER račun, odaberi ga ovdje. Taj korisnik će primati obavijesti u zvoncu.'
                                            ),

                                        DatePicker::make(
                                            'target_date'
                                        )
                                            ->label(
                                                'Rok za provedbu'
                                            )
                                            ->displayFormat(
                                                'd.m.Y.'
                                            )
                                            ->weekStartsOnMonday()
                                            ->timezone(
                                                'Europe/Zagreb'
                                            ),

                                        Select::make(
                                            'status'
                                        )
                                            ->label(
                                                'Status'
                                            )
                                            ->options(
                                                static::statusOptions()
                                            )
                                            ->default(
                                                'Not started'
                                            )
                                            ->required(
                                                fn (
                                                    callable $get
                                                ): bool =>
                                                    $get(
                                                        'observation_type'
                                                    )
                                                    !==
                                                    'Positive Observation'
                                            )
                                            ->live()
                                            ->columns(2),

                                        DatePicker::make(
                                            'completed_at'
                                        )
                                            ->label(
                                                'Datum zatvaranja'
                                            )
                                            ->displayFormat(
                                                'd.m.Y.'
                                            )
                                            ->weekStartsOnMonday()
                                            ->timezone(
                                                'Europe/Zagreb'
                                            )
                                            ->native(false)
                                            ->required(
                                                fn (
                                                    callable $get
                                                ): bool =>
                                                    $get(
                                                        'observation_type'
                                                    )
                                                    !==
                                                    'Positive Observation'
                                                    &&
                                                    $get(
                                                        'status'
                                                    )
                                                    ===
                                                    'Complete'
                                            )
                                            ->visible(
                                                fn (
                                                    callable $get
                                                ): bool =>
                                                    $get(
                                                        'observation_type'
                                                    )
                                                    !==
                                                    'Positive Observation'
                                                    &&
                                                    $get(
                                                        'status'
                                                    )
                                                    ===
                                                    'Complete'
                                            )
                                            ->rules([
                                                'nullable',
                                                'date',
                                                'after_or_equal:incident_date',
                                                'before_or_equal:today',
                                            ])
                                            ->helperText(
                                                'Upiši stvarni datum kada je radnja završena.'
                                            ),

                                        TextInput::make(
                                            'closing_days'
                                        )
                                            ->label(
                                                'Broj dana do zatvaranja'
                                            )
                                            ->disabled()
                                            ->dehydrated(
                                                false
                                            )
                                            ->visible(
                                                fn (
                                                    callable $get
                                                ): bool =>
                                                    $get(
                                                        'observation_type'
                                                    )
                                                    !==
                                                    'Positive Observation'
                                                    &&
                                                    $get(
                                                        'status'
                                                    )
                                                    ===
                                                    'Complete'
                                            )
                                            ->formatStateUsing(
                                                function (
                                                    $state,
                                                    ?Observation $record
                                                ): string {

                                                    if (
                                                        ! $record?->incident_date
                                                        ||
                                                        ! $record?->completed_at
                                                    ) {
                                                        return '-';
                                                    }

                                                    $days =
                                                        $record
                                                            ->incident_date
                                                            ->copy()
                                                            ->startOfDay()
                                                            ->diffInDays(
                                                                $record
                                                                    ->completed_at
                                                                    ->copy()
                                                                    ->startOfDay()
                                                            );

                                                    return
                                                        match (
                                                            $days
                                                        ) {
                                                            0 =>
                                                                '0 dana',

                                                            1 =>
                                                                '1 dan',

                                                            default =>
                                                                $days
                                                                . ' dana',
                                                        };
                                                }
                                            )
                                            ->helperText(
                                                'Broj kalendarskih dana od datuma zapažanja do datuma zatvaranja.'
                                            ),
                                    ]),

                                /*
                                |--------------------------------------------------------------------------
                                | OPIS
                                |--------------------------------------------------------------------------
                                */

                                Section::make(
                                    'Opis zapažanja'
                                )
                                    ->columns(2)
                                    ->schema([

                                        Textarea::make(
                                            'item'
                                        )
                                            ->label(
                                                'Opis zapažanja'
                                            )
                                            ->required()
                                            ->rows(4)
                                            ->maxLength(
                                                2000
                                            )
                                            ->helperText(
                                                fn (
                                                    callable $get
                                                ): string =>
                                                    $get(
                                                        'observation_type'
                                                    )
                                                    ===
                                                    'Positive Observation'
                                                        ? 'Opiši što je dobro napravljeno, uočenu dobru praksu ili pozitivno ponašanje.'
                                                        : 'Opiši zapažanje što jasnije i konkretnije.'
                                            )
                                            ->extraAttributes([
                                                'data-voice-target' =>
                                                    'observation-item',
                                            ]),

                                        Textarea::make(
                                            'action'
                                        )
                                            ->label(
                                                fn (
                                                    callable $get
                                                ): string =>
                                                    $get(
                                                        'observation_type'
                                                    )
                                                    ===
                                                    'Positive Observation'
                                                        ? 'Napomena / prijedlog'
                                                        : 'Potrebna radnja'
                                            )
                                            ->rows(4)
                                            ->maxLength(
                                                2000
                                            )
                                            ->helperText(
                                                fn (
                                                    callable $get
                                                ): string =>
                                                    $get(
                                                        'observation_type'
                                                    )
                                                    ===
                                                    'Positive Observation'
                                                        ? 'Opcionalno – npr. preporuka da se dobra praksa primijeni i na drugim lokacijama.'
                                                        : 'Upiši radnju potrebnu za uklanjanje problema ili smanjenje rizika.'
                                            )
                                            ->extraAttributes([
                                                'data-voice-target' =>
                                                    'observation-action',
                                            ]),

                                        View::make(
                                            'filament.components.observation-voice-button'
                                        )
                                            ->viewData([
                                                'target' =>
                                                    'observation-item',

                                                'label' =>
                                                    'Govori opis zapažanja',
                                            ]),

                                        View::make(
                                            'filament.components.observation-voice-button'
                                        )
                                            ->viewData([
                                                'target' =>
                                                    'observation-action',

                                                'label' =>
                                                    'Govori radnju / napomenu',
                                            ]),
                                    ]),

                                /*
                                |--------------------------------------------------------------------------
                                | FOTOGRAFIJA I KOMENTAR
                                |--------------------------------------------------------------------------
                                */

                                Section::make(
                                    'Fotografija i komentar'
                                )
                                    ->columns(2)
                                    ->schema([

                                        Placeholder::make(
                                            'picture_info'
                                        )
                                            ->label('')
                                            ->content(
                                                '📷 Odaberite jedan način dodavanja fotografije: '
                                                . 'fotografirajte novu fotografiju ili odaberite postojeću iz galerije. '
                                                . 'Moguće je spremiti samo jednu fotografiju po zapažanju.'
                                            )
                                            ->columnSpanFull(),
                                        View::make(
                                            'filament.components.observation-inspection-finding-photo'
                                        )
                                            ->visible(
                                                fn (\Livewire\Component $livewire): bool =>
                                                    $livewire instanceof \App\Filament\Resources\Observations\Pages\CreateObservation
                                                    && filled($livewire->validatedInspectionFindingId)
                                                    && \App\Models\InspectionFinding::query()
                                                        ->whereKey($livewire->validatedInspectionFindingId)
                                                        ->whereNotNull('photo_path')
                                                        ->where('photo_path', '<>', '')
                                                        ->exists()
                                            )
                                            ->columnSpanFull(),
                                        FileUpload::make(
                                            'camera_picture'
                                        )
                                            ->label(
                                                '📷 Fotografiraj'
                                            )
                                            ->image()
                                            ->placeholder('Kliknite ovdje za fotografiranje ili odabir fotografije')
                                            ->preventFilePathTampering()
                                            ->disk(
                                                'local'
                                            )
                                            ->directory(
                                                'observations'
                                            )
                                            ->visibility(
                                                'private'
                                            )
                                            ->maxSize(
                                                30720
                                            )
                                            ->extraInputAttributes([
                                                'accept' =>
                                                    'image/*',

                                                'capture' =>
                                                    'environment',
                                            ])
                                            ->live()
                                            ->afterStateUpdated(
                                                function (
                                                    $state,
                                                    Set $set
                                                ): void {

                                                    if (
                                                        filled(
                                                            $state
                                                        )
                                                    ) {
                                                        $set(
                                                            'picture_path',
                                                            null
                                                        );
                                                    }
                                                }
                                            )
                                            ->helperText(
                                                '📷 Odaberi fotoaparat i snimi novu fotografiju.'
                                            )
                                            ->rules([
                                                function () {
                                                    return function (
                                                        string $attribute,
                                                        mixed $value,
                                                        \Closure $fail
                                                    ): void {
                                                        $ownerId = auth()->user()?->ownerId();

                                                        if (! $ownerId) {
                                                            return;
                                                        }

                                                        if (
                                                            ! app(StorageQuotaService::class)
                                                                ->canUpload($value, $ownerId)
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
                                            'picture_path'
                                        )
                                            ->label(
                                                '🖼️ Odaberi iz galerije'
                                            )
                                            ->image()
                                            ->preventFilePathTampering()
                                            ->disk('local')
                                            ->directory('observations')
                                            ->visibility('private')
                                            ->fetchFileInformation(false)
                                            ->getUploadedFileUsing(
                                                function (
                                                    string $file,
                                                    ?Observation $record
                                                ): ?array {
                                                    if (! $record) {
                                                        return null;
                                                    }

                                                    $path = ObservationPhotoStorage::relativePath($file);

                                                    $recordPath = ObservationPhotoStorage::relativePath(
                                                        $record->picture_path
                                                    );

                                                    // Dozvoljen je samo put koji pripada ovom zapisu.
                                                    if ($path === null || $recordPath !== $path) {
                                                        return null;
                                                    }

                                                    // Sigurna provjera privatne datoteke,
                                                    // uz podršku za stare javne fotografije.
                                                    $fullPath = ObservationPhotoStorage::fullPath($path);

                                                    if ($fullPath === null) {
                                                        return null;
                                                    }

                                                    return [
                                                        'name' => basename($path),
                                                        'size' => (int) filesize($fullPath),
                                                        'type' => mime_content_type($fullPath) ?: null,
                                                        'url' => route('observations.photos.show', [
                                                            'observation' => $record->getKey(),
                                                        ]),
                                                    ];
                                                }
                                            )
                                            ->openable()
                                            ->downloadable()
                                            ->maxSize(
                                                30720
                                            )
                                            ->extraInputAttributes([
                                                'accept' =>
                                                    'image/*',
                                            ])
                                            ->live()
                                            ->afterStateUpdated(
                                                function (
                                                    $state,
                                                    Set $set
                                                ): void {

                                                    if (
                                                        filled(
                                                            $state
                                                        )
                                                    ) {
                                                        $set(
                                                            'camera_picture',
                                                            null
                                                        );
                                                    }
                                                }
                                            )
                                            ->helperText(
                                                function () {
                                                    $ownerId =
                                                        auth()
                                                            ->user()
                                                            ?->ownerId();

                                                    $text =
                                                        '🖼️ Odaberi ranije spremljenu fotografiju iz galerije.';

                                                    if (
                                                        ! $ownerId
                                                    ) {
                                                        return
                                                            $text;
                                                    }

                                                    return
                                                        $text
                                                        . ' Iskorištenost prostora organizacije: '
                                                        . app(
                                                            StorageQuotaService::class
                                                        )
                                                            ->usageText(
                                                                $ownerId
                                                            );
                                                }
                                            )
                                            ->rules([
                                                function () {
                                                    return function (
                                                        string $attribute,
                                                        mixed $value,
                                                        \Closure $fail
                                                    ): void {

                                                        $ownerId =
                                                            auth()
                                                                ->user()
                                                                ?->ownerId();

                                                        if (
                                                            ! $ownerId
                                                        ) {
                                                            return;
                                                        }

                                                        if (
                                                            ! app(
                                                                StorageQuotaService::class
                                                            )
                                                                ->canUpload(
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
                                            ]),

                                        Textarea::make(
                                            'comments'
                                        )
                                            ->label(
                                                'Komentar pri zatvaranju'
                                            )
                                            ->rows(4)
                                            ->visible(
                                                fn (
                                                    callable $get
                                                ): bool =>
                                                    $get(
                                                        'observation_type'
                                                    )
                                                    !==
                                                    'Positive Observation'
                                            )
                                            ->helperText(
                                                'Kod zatvaranja zapažanja upišite kratki komentar o provedenoj radnji i načinu na koji je zapažanje riješeno.'
                                            )
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                    ]),
            ])
            ->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
    TextColumn::make('incident_date')
        ->label('Datum')
        ->date('d.m.Y.')
        ->sortable()
        ->alignment(Alignment::Center)
        ->wrap()
        ->toggleable(),

    static::userTableColumn()
        ->toggleable(),

    TextColumn::make('observation_type')
        ->label('Vrsta zapažanja')
        ->alignment(Alignment::Center)
        ->wrap()
        ->formatStateUsing(fn (?string $state) => static::observationTypeLabel($state))
        ->toggleable(),

    TextColumn::make('source')
        ->label('Izvor')
        ->badge()
        ->alignment(
            Alignment::Center
        )
        ->formatStateUsing(
            fn (?string $state): string =>
                $state === 'qr_public'
                    ? 'QR prijava'
                    : 'Interno'
        )
        ->color(
            fn (?string $state): string =>
                $state === 'qr_public'
                    ? 'success'
                    : 'gray'
        )
        ->icon(
            fn (?string $state): string =>
                $state === 'qr_public'
                    ? 'heroicon-o-qr-code'
                    : 'heroicon-o-user'
        )
        ->toggleable(
            isToggledHiddenByDefault:
                true
        ),

    TextColumn::make('priority')
        ->label('Prioritet')
        ->badge()
        ->icon(
            fn (
                ?string $state,
                Observation $record
            ): ?string =>
                $record->observation_type
                    === 'Positive Observation'
                        ? null
                        : static::priorityIcon(
                            $state
                        )
        )
        ->alignment(
            Alignment::Center
        )
        ->color(
            fn (
                ?string $state,
                Observation $record
            ): string =>
                $record->observation_type
                    === 'Positive Observation'
                        ? 'gray'
                        : static::priorityColor(
                            $state
                        )
        )
        ->formatStateUsing(
            fn (
                ?string $state,
                Observation $record
            ): string =>
                $record->observation_type
                    === 'Positive Observation'
                        ? '—'
                        : (
                            static::priorityOptions()[
                                $state
                            ]
                            ?? (
                                filled($state)
                                    ? $state
                                    : '—'
                            )
                        )
        )
        ->sortable()
        ->extraAttributes(
            fn (
                Observation $record
            ) => [
                'style' =>
                    $record->priority
                        === 'critical'
                            ? 'font-weight:900; text-transform:uppercase;'
                            : '',
            ]
        )
        ->toggleable(),

    TextColumn::make('location')
        ->label('Lokacija')
        ->alignment(Alignment::Center)
        ->wrap()
        ->toggleable(),

    TextColumn::make('workLocation.name')
        ->label('Lokacija / radilište')
        ->getStateUsing(
            function (Observation $record): ?string {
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
        ->placeholder('—')
        ->wrap()
        ->toggleable(
            isToggledHiddenByDefault: true
        ),

    TextColumn::make('item')
        ->label('Opis')
        ->searchable()
        ->html()
        ->formatStateUsing(function (?string $state) {
            $text = trim((string) $state);

            $text = mb_strlen($text) > 55
                ? mb_substr($text, 0, 55) . '...'
                : $text;

            return nl2br(e(wordwrap($text, 18, "\n", true)));
        })
        ->tooltip(fn ($record) => $record->item)
        ->alignment(Alignment::Center)
        ->toggleable(),

    TextColumn::make(
        'potential_incident_type'
    )
        ->label(
            'Vrsta opasnosti'
        )
        ->alignment(
            Alignment::Center
        )
        ->wrap()
        ->formatStateUsing(
            fn (
                ?string $state,
                Observation $record
            ): string =>
                $record->observation_type
                    === 'Positive Observation'
                        ? '—'
                        : (
                            filled($state)
                                ? $state
                                : '—'
                        )
        )
        ->toggleable(),

    ImageColumn::make('picture_path')
        ->label('Slika')
        ->alignment(Alignment::Center)
        ->height(60)
        ->width(90)
        ->extraImgAttributes([
            'style' => '
                width: 90px;
                height: 60px;
                object-fit: cover;
                border-radius: 8px;
            ',
        ])
        ->getStateUsing(function (Observation $record): ?string {
            if (
                ObservationPhotoStorage::relativePath(
                    $record->picture_path
                ) === null
            ) {
                return null;
            }

            return route('observations.photos.show', [
                'observation' => $record->getKey(),
            ]);
        })
        ->url(function (Observation $record): ?string {
            if (
                ObservationPhotoStorage::relativePath(
                    $record->picture_path
                ) === null
            ) {
                return null;
            }

            return route('observations.photos.show', [
                'observation' => $record->getKey(),
            ]);
        })
        ->openUrlInNewTab()
        ->toggleable(),

    TextColumn::make('action')
        ->label('Radnja / Napomena')
        ->searchable()
        ->html()
        ->formatStateUsing(function (?string $state) {
            $text = trim((string) $state);

            $text = mb_strlen($text) > 75
                ? mb_substr($text, 0, 75) . '...'
                : $text;

            return nl2br(e(wordwrap($text, 22, "\n", true)));
        })
        ->tooltip(fn ($record) => $record->action)
        ->toggleable(),

    TextColumn::make('responsible')
        ->label('Odgovorna osoba')
        ->alignment(Alignment::Center)
        ->wrap()
        ->toggleable(),

    TextColumn::make('target_date')
        ->label('Rok za provedbu')
        ->alignment(Alignment::Center)
        ->sortable()
        ->date('d.m.Y.')
        ->badge()
        ->color(fn (Observation $record) =>
            $record->status === 'Complete'
                ? 'success'
                : ExpiryBadge::color($record->target_date)
        )
        ->icon(fn (Observation $record) =>
            $record->status === 'Complete'
                ? 'heroicon-o-check-circle'
                : ExpiryBadge::icon($record->target_date)
        )
        ->iconPosition('before')
        ->tooltip(fn (Observation $record) =>
            $record->status === 'Complete'
                ? 'Zapažanje je završeno'
                : ExpiryBadge::tooltip($record->target_date)
        )
        ->toggleable(),

    TextColumn::make('status')
        ->label('Status')
        ->alignment(Alignment::Center)
        ->badge()
        ->color(fn (?string $state) => static::statusColor($state))
        ->formatStateUsing(fn (?string $state) => static::statusOptions()[$state] ?? $state)
        ->toggleable(),

    TextColumn::make('closing_days')
        ->label('Broj dana')
        ->alignment(Alignment::Center)
        ->getStateUsing(function (Observation $record): string {

            /*
            |--------------------------------------------------------------------------
            | Pozitivno zapažanje
            |--------------------------------------------------------------------------
            |
            | Pozitivno zapažanje nema korektivnu radnju,
            | rok niti vrijeme potrebno za zatvaranje.
            |
            */

            if (
                $record->observation_type
                === 'Positive Observation'
            ) {
                return '—';
            }

            $today = Carbon::today();

            $incidentDate =
                $record->incident_date
                    ? Carbon::parse(
                        $record->incident_date
                    )->startOfDay()
                    : null;

            $targetDate =
                $record->target_date
                    ? Carbon::parse(
                        $record->target_date
                    )->startOfDay()
                    : null;

            $completedAt =
                $record->completed_at
                    ? Carbon::parse(
                        $record->completed_at
                    )->startOfDay()
                    : null;

            /*
            |--------------------------------------------------------------------------
            | Završeno zapažanje
            |--------------------------------------------------------------------------
            |
            | Prikazujemo koliko je kalendarskih dana
            | prošlo od nastanka do zatvaranja.
            |
            */

            if (
                $record->status === 'Complete'
                && $incidentDate
                && $completedAt
            ) {
                $days =
                    $incidentDate
                        ->diffInDays(
                            $completedAt
                        );

                return match ($days) {
                    0 => '0 dana',
                    1 => '1 dan',
                    default =>
                        $days . ' dana',
                };
            }

            /*
            |--------------------------------------------------------------------------
            | Rok još nije istekao
            |--------------------------------------------------------------------------
            */

            if (
                $record->status !== 'Complete'
                && $targetDate
                && $today->lte(
                    $targetDate
                )
            ) {
                $daysLeft =
                    $today->diffInDays(
                        $targetDate
                    );

                return match ($daysLeft) {
                    0 => 'Danas',
                    1 => 'Još 1 dan',
                    default =>
                        'Još '
                        . $daysLeft
                        . ' dana',
                };
            }

            /*
            |--------------------------------------------------------------------------
            | Rok je istekao
            |--------------------------------------------------------------------------
            */

            if (
                $record->status !== 'Complete'
                && $targetDate
                && $today->gt(
                    $targetDate
                )
            ) {
                $daysLate =
                    $targetDate
                        ->diffInDays(
                            $today
                        );

                return match ($daysLate) {
                    1 => 'Kasni 1 dan',
                    default =>
                        'Kasni '
                        . $daysLate
                        . ' dana',
                };
            }

            return '—';
        })
        ->badge()
        ->color(
            function (
                Observation $record
            ): string {

                /*
                * Pozitivna zapažanja nemaju
                * rok ni vrijeme zatvaranja.
                */
                if (
                    $record->observation_type
                    === 'Positive Observation'
                ) {
                    return 'gray';
                }

                $today =
                    Carbon::today();

                $targetDate =
                    $record->target_date
                        ? Carbon::parse(
                            $record->target_date
                        )->startOfDay()
                        : null;

                if (
                    $record->status === 'Complete'
                    && $record->completed_at
                ) {
                    return 'success';
                }

                if (! $targetDate) {
                    return 'gray';
                }

                if (
                    $today->lte(
                        $targetDate
                    )
                ) {
                    return 'warning';
                }

                return 'danger';
            }
        )
        ->tooltip(
            function (
                Observation $record
            ): string {

                /*
                * Pozitivno zapažanje nema
                * workflow korektivne radnje.
                */
                if (
                    $record->observation_type
                    === 'Positive Observation'
                ) {
                    return
                        'Pozitivno zapažanje nema rok za provedbu.';
                }

                $today =
                    Carbon::today();

                $incidentDate =
                    $record->incident_date
                        ? Carbon::parse(
                            $record->incident_date
                        )->startOfDay()
                        : null;

                $targetDate =
                    $record->target_date
                        ? Carbon::parse(
                            $record->target_date
                        )->startOfDay()
                        : null;

                $completedAt =
                    $record->completed_at
                        ? Carbon::parse(
                            $record->completed_at
                        )->startOfDay()
                        : null;

                if (
                    $record->status === 'Complete'
                    && $incidentDate
                    && $completedAt
                ) {
                    return
                        'Broj kalendarskih dana od zapažanja do zatvaranja';
                }

                if (
                    $record->status !== 'Complete'
                    && $targetDate
                    && $today->lte(
                        $targetDate
                    )
                ) {
                    return
                        'Preostali broj dana do roka za zatvaranje';
                }

                if (
                    $record->status !== 'Complete'
                    && $targetDate
                    && $today->gt(
                        $targetDate
                    )
                ) {
                    return
                        'Broj dana kašnjenja nakon isteka roka';
                }

                return
                    'Rok za zatvaranje nije definiran';
            }
        )
        ->toggleable(),

    TextColumn::make('sent_at')
        ->label('Poslano')
        ->dateTime('d.m.Y. H:i')
        ->alignment(Alignment::Center)
        ->toggleable(isToggledHiddenByDefault: true),

    TextColumn::make('comments')
        ->label('Komentar')
        ->limit(20)
        ->wrap()
        ->toggleable(isToggledHiddenByDefault: true),
])
            ->filters([
                SelectFilter::make('work_location_id')
                    ->label('Lokacija / radilište')
                    ->placeholder('Sve lokacije')
                    ->options(
                        fn (): array =>
                            app(
                                WorkLocationActivityLinkService::class
                            )->options(
                                includeInactive: true
                            )
                    )
                    ->visible(
                        fn (): bool =>
                            app(
                                WorkLocationActivityLinkService::class
                            )->options(
                                includeInactive: true
                            ) !== []
                    )
                    ->searchable()
                    ->query(
                        function (
                            Builder $query,
                            array $data
                        ): Builder {
                            $locationId =
                                $data['value'] ?? null;

                            if (
                                blank($locationId)
                                || ! WorkLocationResource::canViewAny()
                            ) {
                                return $query;
                            }

                            $options = app(
                                WorkLocationActivityLinkService::class
                            )->options(
                                includeInactive: true
                            );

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
                                    'observations.work_location_id',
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
                                                'observations.user_id'
                                            )
                                );
                        }
                    ),

                SelectFilter::make('record_state')
                    ->label('Status zapisa')
                    ->placeholder('Odaberi status')
                    ->options([
                        'active'  => 'Aktivni zapisi',
                        'trashed' => 'Deaktivirani zapisi',
                        'all'     => 'Svi zapisi',
                    ])
                    ->query(function (Builder $query, array $data) {
                        $value = $data['value'] ?? null;

                        return match ($value) {
                            'trashed' => $query->onlyTrashed(),
                            'all'     => $query->withTrashed(),
                            default   => $query->withoutTrashed(),
                        };
                    }),

                    SelectFilter::make('responsible')
                    ->label('Odgovorna osoba')
                    ->placeholder('Sve odgovorne osobe')
                    ->options(function (): array {
                        return static::getEloquentQuery()
                            ->whereNotNull('responsible')
                            ->where('responsible', '<>', '')
                            ->distinct()
                            ->orderBy('responsible')
                            ->pluck('responsible', 'responsible')
                            ->toArray();
                    })
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $responsible = $data['value'] ?? null;

                        if (filled($responsible)) {
                            $query->where('responsible', $responsible);
                        }

                        return $query;
                    }),

                SelectFilter::make('status_action')
                    ->label('Zahtijeva radnju')
                    ->placeholder('Sve')
                    ->options([
                        'Not started' => 'Nije započeto',
                        'In progress' => 'U tijeku',
                        'Complete' => 'Završeno',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $status = $data['value'] ?? null;

                        if (filled($status)) {
                            $query->where('status', $status);
                        }

                        return $query;
                    }),

                    SelectFilter::make('action_deadline')
                    ->label('Rok radnje')
                    ->placeholder('Svi rokovi')
                    ->options([
                        'expired' => 'Isteklo',
                        'expiring' => 'Ističe u sljedećih 30 dana',
                        'today' => 'Ističe danas',
                        'without_deadline' => 'Bez upisanog roka',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        return match ($value) {
                            'expired' => $query
                                ->whereIn('status', ['Not started', 'In progress'])
                                ->whereNotNull('target_date')
                                ->whereDate('target_date', '<', Carbon::today()),

                            'expiring' => $query
                                ->whereIn('status', ['Not started', 'In progress'])
                                ->whereNotNull('target_date')
                                ->whereDate('target_date', '>=', Carbon::today())
                                ->whereDate(
                                    'target_date',
                                    '<=',
                                    Carbon::today()->addDays(30)
                                ),

                            'today' => $query
                                ->whereIn('status', ['Not started', 'In progress'])
                                ->whereDate('target_date', Carbon::today()),

                            'without_deadline' => $query
                                ->whereIn('status', ['Not started', 'In progress'])
                                ->whereNull('target_date'),

                            default => $query,
                        };
                    }),

                SelectFilter::make('observation_type')
                    ->label('Vrsta zapažanja')
                    ->placeholder('Sve')
                    ->options(static::observationTypeOptions())
                    ->query(fn (Builder $query, array $data) =>
                        filled($data['value'] ?? null)
                            ? $query->where('observation_type', $data['value'])
                            : $query
                    ),

                SelectFilter::make('priority')
                    ->label('Prioritet')
                    ->placeholder('Svi prioriteti')
                    ->options(static::priorityOptions()),

                SelectFilter::make('year')
                    ->label('Godina nastanka')
                    ->placeholder('Sve godine')
                    ->options(fn () => static::getYearOptions())
                    ->query(function (Builder $query, array $data) {
                        $year = $data['value'] ?? null;

                        if (filled($year)) {
                            $query->whereYear('incident_date', (int) $year);
                        }

                            return $query;
                    }),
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
            ->paginated([10, 25, 50, 100, 'all'])
            ->actions([
                ActionGroup::make([
                    ViewAction::make()
                        ->label('Prikaži')
                        ->url(function (
                            Observation $record
                        ): string {
                            $parameters = [
                                'record' => $record,
                            ];

                            $pregled =
                                request()->query('pregled');

                            if (
                                in_array(
                                    $pregled,
                                    [
                                        'isteklo',
                                        'uskoro',
                                    ],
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

                    Action::make('editObservation')
                        ->label('Uredi')
                        ->icon(Heroicon::PencilSquare)
                        ->color('warning')
                        ->visible(
                            fn (Observation $record): bool =>
                                ! $record->trashed()
                                && static::canEdit($record)
                        )
                        ->action(function (
                            Observation $record
                        ) {
                            abort_unless(
                                ! $record->trashed()
                                && static::canEdit($record),
                                403,
                                'Nemate ovlasti za uređivanje ovog zapažanja.'
                            );

                            $parameters = [
                                'record' => $record,
                            ];

                            $pregled =
                                request()->query('pregled');

                            if (
                                in_array(
                                    $pregled,
                                    [
                                        'isteklo',
                                        'uskoro',
                                    ],
                                    true
                                )
                            ) {
                                $parameters['pregled'] =
                                    $pregled;
                            }

                            return redirect(
                                static::getUrl(
                                    'edit',
                                    $parameters
                                )
                            );
                        }),

                    Action::make('send_observation')
                        ->label('Pošalji zapažanje / podsjetnik')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('info')
                        ->modalHeading('Pošalji obavijest odgovornoj osobi')
                        ->modalDescription(
                            'Upiši e-mail odgovorne osobe ili druge osobe koju želiš obavijestiti o zapažanju, potrebnoj radnji i roku za provedbu.'
                        )
                        ->modalSubmitActionLabel('Pošalji e-mail')
                        ->modalCancelActionLabel('Odustani')
                        ->visible(
                            fn (Observation $record): bool =>
                                ! $record->trashed()
                                && static::canEdit($record)
                        )
                        ->form([
                            TagsInput::make('emails')
                                ->label('Primatelji')
                                ->placeholder('Upiši e-mail i pritisni Enter')
                                ->helperText('Možeš upisati jednu ili više e-mail adresa.')
                                ->default(fn (Observation $record): array =>
                                    is_array($record->notification_emails)
                                        ? $record->notification_emails
                                        : []
                                )
                                ->required(),
                        ])
                        ->action(function (Observation $record, array $data): void {

                            abort_unless(
                                ! $record->trashed()
                                && static::canEdit($record),
                                403,
                                'Nemate ovlasti za slanje ovog zapažanja.'
                            );

                            $emails = collect($data['emails'] ?? [])
                                ->map(fn ($email): string => trim((string) $email))
                                ->filter(fn ($email): bool =>
                                    filled($email)
                                    && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
                                )
                                ->unique()
                                ->values()
                                ->all();

                            if (empty($emails)) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Zapažanje nije poslano')
                                    ->body('Upišite barem jednu ispravnu e-mail adresu.')
                                    ->warning()
                                    ->persistent()
                                    ->send();

                                return;
                            }

                            try {
                                foreach ($emails as $email) {
                                    Mail::to($email)->send(
                                        new ObservationNotificationMail($record)
                                    );
                                }

                                $record->updateQuietly([
                                    'notification_emails' => $emails,
                                    'sent_at' => now(),
                                ]);

                                $user = Auth::user();

                                ActivityLog::create([
                                    'user_id' => $user?->id,
                                    'owner_id' => $user?->ownerId(),
                                    'module' => 'Zapažanja',
                                    'action' => 'sent',
                                    'record_type' => $record::class,
                                    'record_id' => $record->getKey(),
                                    'title' => 'Zapažanje poslano e-mailom',
                                    'description' =>
                                        'Zapažanje na lokaciji „'
                                        . ($record->location ?: 'Nije navedena')
                                        . '” poslano je na: '
                                        . implode(', ', $emails),
                                    'url' => ObservationResource::getUrl('view', [
                                        'record' => $record,
                                    ]),
                                    'ip_address' => request()->ip(),
                                ]);

                                \Filament\Notifications\Notification::make()
                                    ->title('Zapažanje je poslano')
                                    ->body(
                                        count($emails) === 1
                                            ? 'Poruka je poslana na jednu e-mail adresu.'
                                            : 'Poruka je poslana na ' . count($emails) . ' e-mail adrese.'
                                    )
                                    ->success()
                                    ->send();
                            } catch (\Throwable $exception) {
                                report($exception);

                                \Filament\Notifications\Notification::make()
                                    ->title('Slanje nije uspjelo')
                                    ->body('Došlo je do pogreške pri slanju e-maila. Pokušajte ponovno.')
                                    ->danger()
                                    ->persistent()
                                    ->send();
                            }
                        }),
                    DeleteAction::make()
                        ->label('Deaktiviraj')
                        ->requiresConfirmation()
                        ->before(
                            static::beforeModulePermission('delete')
                        )
                        ->visible(
                            fn (Observation $record): bool =>
                                ! $record->trashed()
                                && static::canDelete($record)
                        ),

                    RestoreAction::make()
                        ->label('Vrati')
                        ->requiresConfirmation()
                        ->before(
                            static::beforeModulePermission('delete')
                        )
                        ->visible(
                            fn (Observation $record): bool =>
                                $record->trashed()
                                && static::canRestore($record)
                        ),
                    ForceDeleteAction::make()
                        ->label('Trajno obriši')
                        ->requiresConfirmation()
                        ->before(
                            static::beforeModulePermission('delete')
                        )
                        ->visible(
                            fn (Observation $record): bool =>
                                $record->trashed()
                                && static::canForceDelete($record)
                        ),
                ])
                    ->icon(Heroicon::EllipsisVertical)
                    ->label(''),
            ])
            ->bulkActions([
                DeleteBulkAction::make()
                    ->label('Deaktiviraj označeno')
                    ->requiresConfirmation()
                    ->before(
                        static::beforeModulePermission('delete')
                    )
                    ->modalHeading('Deaktiviraj odabrana zapažanja')
                    ->modalDescription(
                        'Jesi li siguran/a da želiš deaktivirati odabrana zapažanja?'
                    )
                    ->modalSubmitActionLabel('Deaktiviraj')
                    ->modalCancelActionLabel('Odustani')
                    ->visible(
                        fn (HasTable $livewire): bool =>
                            ! self::isOnlyTrashed($livewire)
                            && static::canDeleteAny()
                    )
                    ->deselectRecordsAfterCompletion(),

                RestoreBulkAction::make()
                    ->label('Vrati označeno')
                    ->requiresConfirmation()
                    ->before(
                        static::beforeModulePermission('delete')
                    )
                    ->modalHeading('Vrati odabrano')
                    ->modalDescription('Jesi li siguran/a da želiš to učiniti?')
                    ->modalSubmitActionLabel('Vrati')
                    ->modalCancelActionLabel('Odustani')
                    ->visible(
                        fn (HasTable $livewire): bool =>
                            self::isOnlyTrashed($livewire)
                            && static::canRestoreAny()
                    ),

                ForceDeleteBulkAction::make()
                    ->label('Trajno obriši označeno')
                    ->requiresConfirmation()
                    ->before(
                        static::beforeModulePermission('delete')
                    )
                    ->modalHeading('Trajno obriši odabrana zapažanja')
                    ->modalDescription(
                        'Jesi li siguran/a da želiš trajno obrisati odabrana zapažanja? Ova radnja se ne može poništiti.'
                    )
                    ->modalSubmitActionLabel('Trajno obriši')
                    ->modalCancelActionLabel('Odustani')
                    ->visible(
                        fn (HasTable $livewire): bool =>
                            static::canForceDeleteAny()
                    )
                    ->deselectRecordsAfterCompletion(),
            ])
            ->defaultSort('incident_date', 'desc');
    }

    private static function isOnlyTrashed(HasTable $livewire): bool
    {
        $state = $livewire->getTableFilterState('record_state');
        $value = data_get($state, 'value');

        return $value === 'trashed';
    }

    protected static function getYearOptions(): array
    {
        return static::getEloquentQuery()
            ->selectRaw('YEAR(incident_date) as year')
            ->whereNotNull('incident_date')
            ->distinct()
            ->orderByDesc('year')
            ->pluck('year', 'year')
            ->toArray();
    }

    public static function getWidgets(): array
    {
        return [
            \App\Filament\Resources\Observations\Widgets\ObservationStatsTopRow::class,
            \App\Filament\Resources\Observations\Widgets\ObservationStatsBottomRow::class,
            \App\Filament\Resources\Observations\Widgets\ObservationMonthlySummary::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListObservations::route('/'),
            'create' => Pages\CreateObservation::route('/create'),
            'reports' => Pages\ObservationReports::route('/reports'),
            'edit' => Pages\EditObservation::route('/{record}/edit'),
            'view' => Pages\ViewObservation::route('/{record}'),
        ];
    }
}
