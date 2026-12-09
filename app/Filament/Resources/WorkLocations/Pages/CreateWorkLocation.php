<?php

namespace App\Filament\Resources\WorkLocations\Pages;

use App\Filament\Resources\WorkLocations\WorkLocationResource;
use Filament\Resources\Pages\CreateRecord;

class CreateWorkLocation extends CreateRecord
{
    protected static string $resource =
        WorkLocationResource::class;

    protected function mutateFormDataBeforeCreate(
        array $data
    ): array {
        return WorkLocationResource::prepareFormData(
            $data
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
