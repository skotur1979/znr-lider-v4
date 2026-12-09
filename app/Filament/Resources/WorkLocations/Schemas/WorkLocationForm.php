<?php

namespace App\Filament\Resources\WorkLocations\Schemas;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\WorkLocation;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class WorkLocationForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([

                /*
                |--------------------------------------------------------------------------
                | Osnovni podaci
                |--------------------------------------------------------------------------
                */

                Section::make('Osnovni podaci')
                    ->icon('heroicon-o-map-pin')
                    ->schema([

                        TextInput::make('name')
                            ->label('Naziv lokacije ili radilišta')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),

                        TextInput::make('code')
                            ->label('Interna oznaka')
                            ->maxLength(100)
                            ->placeholder('npr. RAD-2027-001'),

                        Select::make('type')
                            ->label('Vrsta lokacije')
                            ->options(
                                WorkLocation::typeOptions()
                            )
                            ->default(
                                WorkLocation::TYPE_SITE
                            )
                            ->required()
                            ->native(false)
                            ->live(),

                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Adresa i mjesto
                |--------------------------------------------------------------------------
                */

                Section::make('Adresa i mjesto')
                    ->icon('heroicon-o-building-office')
                    ->schema([

                        TextInput::make('address')
                            ->label('Ulica i kućni broj')
                            ->maxLength(255)
                            ->columnSpanFull(),

                        TextInput::make('postal_code')
                            ->label('Poštanski broj')
                            ->maxLength(20),

                        TextInput::make('city')
                            ->label('Mjesto')
                            ->maxLength(150),

                        TextInput::make('country')
                            ->label('Država')
                            ->default('Hrvatska')
                            ->maxLength(100),

                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Odgovorna osoba i kontakt
                |--------------------------------------------------------------------------
                */

                Section::make('Odgovorna osoba i kontakt')
                    ->icon('heroicon-o-user-circle')
                    ->schema([

                        Select::make('responsible_employee_id')
                            ->label('Odabir zaposlenika')
                            ->options(
                                fn (?WorkLocation $record): array =>
                                    WorkLocationResource::
                                        responsibleEmployeeOptions(
                                            $record
                                        )
                            )
                            ->searchable()
                            ->native(false)
                            ->live()
                            ->placeholder('Odaberi zaposlenika')
                            ->helperText(
                                'Neobavezno. Odaberi zaposlenika iz postojeće evidencije ili upiši odgovornu osobu ručno.'
                            )
                            ->visible(
                                fn (): bool =>
                                    EmployeeResource::canViewAny()
                            )
                            ->dehydrated(
                                fn (): bool =>
                                    EmployeeResource::canViewAny()
                            )
                            ->columnSpanFull(),

                        TextInput::make('responsible_name')
                            ->label('Ime i prezime')
                            ->maxLength(255)
                            ->disabled(
                                fn (
                                    Get $get,
                                    ?WorkLocation $record
                                ): bool =>
                                    filled(
                                        $get('responsible_employee_id')
                                    )
                                    || (
                                        ! EmployeeResource::canViewAny()
                                        && filled(
                                            $record?->responsible_employee_id
                                        )
                                    )
                            )
                            ->helperText(
                                'Slobodan unos ako odgovorna osoba nije odabrana iz evidencije zaposlenika.'
                            ),

                        TextInput::make('responsible_position')
                            ->label('Funkcija')
                            ->maxLength(255)
                            ->placeholder('npr. Voditelj radilišta'),

                        TextInput::make('responsible_phone')
                            ->label('Telefon / mobitel')
                            ->tel()
                            ->maxLength(100),

                        TextInput::make('responsible_email')
                            ->label('E-mail')
                            ->email()
                            ->maxLength(255),

                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Podaci o radilištu
                |--------------------------------------------------------------------------
                */

                Section::make('Razdoblje izvođenja radova')
                    ->icon('heroicon-o-calendar-days')
                    ->schema([

                        DatePicker::make('start_date')
                            ->label('Datum početka')
                            ->displayFormat('d.m.Y.')
                            ->native(false),

                        DatePicker::make('planned_end_date')
                            ->label('Planirani datum završetka')
                            ->displayFormat('d.m.Y.')
                            ->native(false),

                    ])
                    ->columns(2)
                    ->visible(
                        fn (Get $get): bool =>
                            in_array(
                                $get('type'),
                                [
                                    WorkLocation::TYPE_WORKSITE,
                                    WorkLocation::TYPE_CONSTRUCTION_SITE,
                                ],
                                true
                            )
                    )
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Investitor i projekt
                |--------------------------------------------------------------------------
                */

                Section::make('Podaci o projektu')
                    ->icon('heroicon-o-briefcase')
                    ->schema([

                        TextInput::make('client')
                            ->label('Investitor / naručitelj')
                            ->maxLength(255),

                        TextInput::make('project_number')
                            ->label('Broj projekta / ugovora')
                            ->maxLength(150),

                    ])
                    ->columns(2)
                    ->visible(
                        fn (Get $get): bool =>
                            in_array(
                                $get('type'),
                                [
                                    WorkLocation::TYPE_WORKSITE,
                                    WorkLocation::TYPE_CONSTRUCTION_SITE,
                                ],
                                true
                            )
                    )
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Dodatni podaci
                |--------------------------------------------------------------------------
                */

                Section::make('Dodatni podaci')
                    ->icon('heroicon-o-document-text')
                    ->schema([

                        Textarea::make('description')
                            ->label('Opis lokacije ili radova')
                            ->rows(4)
                            ->columnSpanFull(),

                        Textarea::make('notes')
                            ->label('Napomena')
                            ->rows(3)
                            ->columnSpanFull(),

                    ])
                    ->columnSpanFull(),
            ]);
    }
}
