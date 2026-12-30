<?php

namespace App\Filament\Resources\Inspections\Pages;

use App\Exports\InspectionsExport;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\Inspections\InspectionResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Maatwebsite\Excel\Facades\Excel;

class ListInspections extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource = InspectionResource::class;

    /**
     * Filter povezane lokacije/radilišta prikazuje pripadajuću kolonu.
     * Postojeća pravila vidljivosti i ovlasti ostaju u resursu.
     */
    protected function getFilterRequiredColumns(): array
    {
        return $this->hasColumnVisibilityFilterValue('work_location_id')
            ? ['workLocation.name']
            : [];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Novi nadzor')
                ->icon('heroicon-o-plus')
                ->visible(
                    fn (): bool =>
                        InspectionResource::canCreate()
                )
                ->before(
                    InspectionResource::beforeModulePermission(
                        'create'
                    )
                ),
                
            Action::make('create_five_s')
                ->label('Novi 5S nadzor')
                ->icon('heroicon-o-squares-2x2')
                ->color('success')
                ->visible(
                    fn (): bool =>
                        InspectionResource::canCreate()
                )
                ->url(fn () => static::getResource()::getUrl(
                    'create',
                    [
                        'inspection_type' => 'five_s',
                    ]
                )),

            Action::make('exportExcel')
                ->label('Izvoz u Excel')
                ->icon('heroicon-o-document-arrow-down')
                ->color('success')
                ->action(function () {
                    if (
                        ! InspectionResource::allowsModulePermission(
                            'view'
                        )
                    ) {
                        return null;
                    }

                    return Excel::download(
                        new InspectionsExport(),
                        'nadzori-'
                            . now()->format('Y-m-d')
                            . '.xlsx'
                        );
                }),
        ];
    }
}