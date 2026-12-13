<?php

namespace App\Filament\Resources\WorkLocations\Schemas;

use App\Models\WorkLocation;
use App\Services\WorkLocationActivitySummaryService;
use App\Support\SecureFilePreview;
use Illuminate\Support\HtmlString;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

class WorkLocationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                /*
                |--------------------------------------------------------------------------
                | Statistika i rokovi lokacije
                |--------------------------------------------------------------------------
                */

                                Section::make('Stanje lokacije')
                    ->icon('heroicon-o-chart-bar')
                    ->schema([

                        View::make(
                            'filament.work-locations.statistics'
                        )
                            ->columnSpanFull(),

                    ])
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Sigurnost i aktivnosti
                |--------------------------------------------------------------------------
                */

                Section::make('Sigurnost i aktivnosti')
                    ->icon('heroicon-o-shield-check')
                    ->schema([

                        View::make(
                            'filament.work-locations.activities'
                        )
                            ->columnSpanFull(),

                    ])
                    ->visible(
                        fn (WorkLocation $record): bool =>
                            app(
                                WorkLocationActivitySummaryService::class
                            )->canViewActivities($record)
                    )
                    ->collapsible()
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Osnovni podaci
                |--------------------------------------------------------------------------
                */

                Section::make('Osnovni podaci')
                    ->icon('heroicon-o-map-pin')
                    ->schema([

                        TextEntry::make('name')
                            ->label('Naziv lokacije'),

                        TextEntry::make('code')
                            ->label('Interna oznaka')
                            ->placeholder('—'),

                        TextEntry::make('type')
                            ->label('Vrsta lokacije')
                            ->badge()
                            ->formatStateUsing(
                                fn (string $state): string =>
                                    WorkLocation::typeOptions()[$state]
                                    ?? $state
                            ),

                        TextEntry::make('status')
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
                            ),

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

                        TextEntry::make('address')
                            ->label('Adresa')
                            ->placeholder('—'),

                        TextEntry::make('postal_code')
                            ->label('Poštanski broj')
                            ->placeholder('—'),

                        TextEntry::make('city')
                            ->label('Mjesto')
                            ->placeholder('—'),

                        TextEntry::make('country')
                            ->label('Država')
                            ->placeholder('—'),

                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Odgovorna osoba
                |--------------------------------------------------------------------------
                */

                Section::make('Odgovorna osoba i kontakt')
                    ->icon('heroicon-o-user-circle')
                    ->schema([

                        TextEntry::make('responsible_name')
                            ->label('Ime i prezime')
                            ->placeholder('—'),

                        TextEntry::make('responsible_position')
                            ->label('Funkcija')
                            ->placeholder('—'),

                        TextEntry::make('responsible_phone')
                            ->label('Telefon / mobitel')
                            ->placeholder('—'),

                        TextEntry::make('responsible_email')
                            ->label('E-mail')
                            ->placeholder('—'),

                    ])
                    ->columns(2)
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Razdoblje izvođenja radova
                |--------------------------------------------------------------------------
                */

                Section::make('Razdoblje izvođenja radova')
                    ->icon('heroicon-o-calendar-days')
                    ->schema([

                        TextEntry::make('start_date')
                            ->label('Datum početka')
                            ->date('d.m.Y.')
                            ->placeholder('—'),

                        TextEntry::make('planned_end_date')
                            ->label('Planirani završetak')
                            ->date('d.m.Y.')
                            ->placeholder('—')
                            ->color(
                                fn (WorkLocation $record): string =>
                                    $record->isPlannedEndOverdue()
                                        ? 'danger'
                                        : 'gray'
                            ),

                        TextEntry::make('actual_end_date')
                            ->label('Stvarni završetak')
                            ->date('d.m.Y.')
                            ->placeholder('—'),

                        TextEntry::make('remaining_days')
                            ->label('Preostalo do završetka')
                            ->state(
                                function (
                                    WorkLocation $record
                                ): string {

                                    if (
                                        ! $record->planned_end_date
                                        || ! $record->isAvailableForAssignments()
                                    ) {
                                        return '—';
                                    }

                                    $days = (int) today()->diffInDays(
                                        $record->planned_end_date,
                                        false
                                    );

                                    if ($days < 0) {
                                        return 'Prekoračeno '
                                            . abs($days)
                                            . ' dana';
                                    }

                                    if ($days === 0) {
                                        return 'Danas';
                                    }

                                    return $days . ' dana';
                                }
                            )
                            ->badge()
                            ->color(
                                fn (WorkLocation $record): string =>
                                    $record->isPlannedEndOverdue()
                                        ? 'danger'
                                        : 'gray'
                            ),

                    ])
                    ->columns(2)
                    ->visible(
                        fn (WorkLocation $record): bool =>
                            $record->isTemporary()
                    )
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Podaci o projektu
                |--------------------------------------------------------------------------
                */

                Section::make('Podaci o projektu')
                    ->icon('heroicon-o-briefcase')
                    ->schema([

                        TextEntry::make('client')
                            ->label('Investitor / naručitelj')
                            ->placeholder('—'),

                        TextEntry::make('project_number')
                            ->label('Broj projekta / ugovora')
                            ->placeholder('—'),

                    ])
                    ->columns(2)
                    ->visible(
                        fn (WorkLocation $record): bool =>
                            $record->isTemporary()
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

                        TextEntry::make('description')
                            ->label('Opis lokacije ili radova')
                            ->placeholder('—')
                            ->columnSpanFull(),

                        TextEntry::make('notes')
                            ->label('Napomena')
                            ->placeholder('—')
                            ->columnSpanFull(),

                    ])
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Privatni prilozi lokacije
                |--------------------------------------------------------------------------
                */

                Section::make('Prilozi lokacije')
                    ->icon('heroicon-o-paper-clip')
                    ->schema([

                        TextEntry::make('attachment_links')
                            ->label('Dokumenti i fotografije')
                            ->state(
                                function (
                                    WorkLocation $record
                                ): HtmlString {

                                    $links = [];

                                    foreach (
                                        $record->attachments ?? []
                                        as $file
                                    ) {

                                        if (
                                            ! is_string($file)
                                            || ! $record->hasAttachment($file)
                                        ) {
                                            continue;
                                        }

                                        $url = SecureFilePreview::url(
                                            $file,
                                            30,
                                            'local'
                                        );

                                        if (! $url) {
                                            continue;
                                        }

                                        $name = preg_replace(
                                            '/^[A-Z0-9]{26}_/',
                                            '',
                                            basename($file)
                                        ) ?? basename($file);

                                        $links[] =
                                            '<a href="'
                                            . e($url)
                                            . '" target="_blank"'
                                            . ' rel="noopener noreferrer"'
                                            . ' style="'
                                            . 'display:inline-flex;'
                                            . 'align-items:center;'
                                            . 'padding:8px 12px;'
                                            . 'margin:4px 6px 4px 0;'
                                            . 'border-radius:8px;'
                                            . 'background:rgba(245,158,11,0.12);'
                                            . 'color:#f59e0b;'
                                            . 'font-weight:600;'
                                            . 'text-decoration:none;'
                                            . '">'
                                            . '📎 '
                                            . e($name)
                                            . '</a>';
                                    }

                                    if ($links === []) {
                                        return new HtmlString(
                                            'Nema evidentiranih priloga.'
                                        );
                                    }

                                    return new HtmlString(
                                        implode('', $links)
                                    );
                                }
                            )
                            ->html()
                            ->columnSpanFull(),

                    ])
                    ->columnSpanFull(),

                /*
                |--------------------------------------------------------------------------
                | Evidencija zapisa
                |--------------------------------------------------------------------------
                */

                Section::make('Evidencija zapisa')
                    ->schema([

                        TextEntry::make('created_at')
                            ->label('Kreirano')
                            ->dateTime('d.m.Y. H:i'),

                        TextEntry::make('updated_at')
                            ->label('Posljednja izmjena')
                            ->dateTime('d.m.Y. H:i'),

                        TextEntry::make('archived_at')
                            ->label('Arhivirano')
                            ->dateTime('d.m.Y. H:i')
                            ->placeholder('—'),

                    ])
                    ->columns(3)
                    ->collapsed()
                    ->columnSpanFull(),

            ])
            ->columns(1);
    }
}
