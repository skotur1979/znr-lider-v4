<?php

namespace App\Filament\Resources\FirstAidKits\Pages;

use App\Exports\FirstAidKitsExport;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\FirstAidKits\FirstAidKitResource;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions;
use App\Filament\Resources\Pages\BaseListRecords;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;

class ListFirstAidKits extends BaseListRecords
{
    use ShowsFilterColumns;

    protected static string $resource = FirstAidKitResource::class;

    /**
     * Filter isteklih stavki i pregled s nadzorne ploče odnose se
     * na rokove sadržaja ormarića, a ne na datum pregleda ormarića.
     */
    protected function getFilterRequiredColumns(): array
    {
        if (
            data_get($this->getTableFilterState('expired_items'), 'value') === 'expired'
            || in_array($this->getFirstAidOverview(), ['isteklo', 'uskoro'], true)
        ) {
            return ['items_summary'];
        }

        return [];
    }

    public function getTitle(): string
    {
        return 'Prva pomoć';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Nova prva pomoć')
                ->icon('heroicon-o-plus'),

            Actions\Action::make('export_pdf')
                ->label('Izvoz u PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('warning')
                ->action(function () {
                    $kits = $this->getFilteredSortedTableQuery()
                        ->with(['items' => fn ($q) => $q->orderBy('valid_until')])
                        ->withCount('items')
                        ->get();

                    $pdf = Pdf::loadView('pdf.first-aid-kits', [
                        'kits' => $kits,
                    ])
                        ->setPaper('a4', 'landscape')
                        ->setOptions([
                            'isHtml5ParserEnabled' => true,
                            'isRemoteEnabled' => false,
                            'isPhpEnabled' => false,
                            'dpi' => 96,
                            'defaultFont' => 'DejaVu Sans',
                        ]);

                    return response()->streamDownload(
                        fn () => print($pdf->output()),
                        'prva-pomoc-ormarici-' . now()->format('Y-m-d') . '.pdf'
                    );
                }),

            Actions\Action::make('export_excel')
                ->label('Izvoz u Excel')
                ->icon('heroicon-o-document-arrow-down')
                ->color('success')
                ->action(fn () => Excel::download(
                    new FirstAidKitsExport(
                    $this->getFilteredSortedTableQuery()
                ),
                    'prva-pomoc-ormarici-' . now()->format('Y-m-d') . '.xlsx'
                )),
        ];
    }

    /**
     * Isti pregled s nadzorne ploče koristi se za upit i vidljivost kolona.
     */
    protected function getFirstAidOverview(): mixed
    {
        return request()->query('pregled')
            ?? data_get(request()->query(), 'tableFilters.pregled.value')
            ?? data_get(request()->query(), 'filters.pregled.value');
    }

    protected function getTableQuery(): Builder
    {
        $query = parent::getTableQuery();

        $pregled = $this->getFirstAidOverview();

        return match ($pregled) {
            'uskoro' => $query->whereHas('items', function (Builder $q): void {
                $q->whereNotNull('valid_until')
                    ->whereDate('valid_until', '>=', Carbon::today())
                    ->whereDate('valid_until', '<=', Carbon::today()->addDays(30));
            }),

            'isteklo' => $query->whereHas('items', function (Builder $q): void {
                $q->whereNotNull('valid_until')
                    ->whereDate('valid_until', '<', Carbon::today());
            }),

            default => $query,
        };
    }
}