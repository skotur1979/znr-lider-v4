<?php

namespace App\Filament\Resources\DocumentationItems\Pages;

use App\Filament\Resources\DocumentationItems\DocumentationItemResource;
use App\Filament\Resources\WorkLocations\Actions\ManageWorkLocationsAction;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewDocumentationItem extends ViewRecord
{
    protected static string $resource =
        DocumentationItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('qrCode')
                ->label('QR kod')
                ->icon('heroicon-o-qr-code')
                ->color('success')
                ->url(
                    fn (): string =>
                        route(
                            'documentation.qr.admin',
                            [
                                'documentationItem' =>
                                    $this->getRecord(),
                            ]
                        )
                )
                ->openUrlInNewTab()
                ->visible(
                    fn (): bool =>
                        (int) $this->getRecord()->user_id > 0
                        && DocumentationItemResource::canView(
                            $this->getRecord()
                        )
                ),
            ManageWorkLocationsAction::make(
                $this->getRecord(),
                'documentation'
            ),
            EditAction::make()
                ->label('Uredi')
                ->color('warning')
                ->icon('heroicon-o-pencil-square'),
        ];
    }
}