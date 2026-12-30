<?php

namespace App\Filament\Resources\Kpis\Pages;

use App\Exports\KpisExport;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\Kpis\KpiResource;
use App\Services\KpiCalculationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Maatwebsite\Excel\Facades\Excel;

class ListKpis extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource = KpiResource::class;

    /**
     * Primijenjeni filteri privremeno prikazuju pripadajuće kolone.
     * Status zapisa odnosi se na arhivu, a ne na KPI status ili aktivnost.
     */
    protected function getFilterRequiredColumns(): array
    {
        $columns = [];

        foreach (['category', 'calculation_type'] as $name) {
            if ($this->hasColumnVisibilityFilterValue($name)) {
                $columns[] = $name;
            }
        }

        return $columns;
    }

    public function getHeading(): string|Htmlable
    {
        return new HtmlString('
            <div class="flex items-center gap-2">
                <span>KPI</span>

                <span
                    title="KPI = Key Performance Indicators (Ključni pokazatelji uspješnosti)"
                    class="cursor-help text-primary-500"
                >
                    ⓘ
                </span>
            </div>
        ');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('dashboard')
                ->label('KPI Dashboard')
                ->icon('heroicon-o-chart-bar-square')
                ->color('info')
                ->url(
                    static::getResource()::getUrl('dashboard')
                ),

            Action::make('reports')
                ->label('Izvještaji')
                ->icon('heroicon-o-document-chart-bar')
                ->color('gray')
                ->url(
                    static::getResource()::getUrl('reports')
                ),

            Action::make('manual_entry')
                ->label('Ručni unos')
                ->icon('heroicon-o-table-cells')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        auth()->user()?->isSuperAdmin() !== true
                )
                ->url(
                    static::getResource()::getUrl('bulk-entry')
                ),

            Action::make('generate_current_month')
                ->label('Ažuriraj tekući mjesec')
                ->icon('heroicon-o-arrow-path')
                ->color('success')
                ->requiresConfirmation()
                ->visible(
                    fn (): bool =>
                        auth()->user()?->isSuperAdmin() !== true
                )
                ->modalHeading(
                    'Ažuriranje automatskih KPI vrijednosti'
                )
                ->modalDescription(
                    'Sustav će ponovno izračunati automatske i formula KPI vrijednosti za tekući mjesec. '
                    . 'Postojeće vrijednosti za isti mjesec bit će ažurirane. '
                    . 'Ručno unesene KPI vrijednosti neće se mijenjati.'
                )
                ->modalSubmitActionLabel(
                    'Ažuriraj KPI'
                )
                ->action(function (): void {
                    $result = app(
                        KpiCalculationService::class
                    )->generateForMonth(
                        now()->month,
                        now()->year
                    );

                    Notification::make()
                        ->title(
                            'KPI vrijednosti su ažurirane.'
                        )
                        ->body(
                            'Kreirano: '
                            . ($result['generated'] ?? 0)
                            . ' | Ažurirano: '
                            . ($result['updated'] ?? 0)
                            . ' | Preskočeno: '
                            . ($result['skipped'] ?? 0)
                        )
                        ->success()
                        ->send();
                }),

            Action::make('exportExcel')
                ->label('Izvoz u Excel')
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('success')
                ->action(function () {
                    return Excel::download(
                        new KpisExport(),
                        'kpi-'
                            . now()->format('Y-m-d')
                            . '.xlsx'
                    );
                }),

            Action::make('create')
                ->label('Novi KPI')
                ->icon('heroicon-o-plus')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        KpiResource::canCreate()
                )
                ->url(
                    static::getResource()::getUrl('create')
                ),
        ];
    }
}