<?php

namespace App\Filament\Resources\WorkLocations\Pages;

use App\Filament\Resources\WorkLocations\WorkLocationResource;
use Filament\Resources\Pages\EditRecord;

class EditWorkLocation extends EditRecord
{
    protected static string $resource =
        WorkLocationResource::class;

    protected function mutateFormDataBeforeSave(
        array $data
    ): array {
        return WorkLocationResource::prepareFormData(
            $data,
            $this->getRecord()
        );
    }

    protected function getRedirectUrl(): string
    {
        return WorkLocationResource::getUrl(
            'view',
            [
                'record' => $this->record,
            ]
        );
    }

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }
}
