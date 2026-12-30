<?php

namespace App\Filament\Resources\Miscellaneouses\Pages;

use App\Filament\Concerns\InteractsWithModulePagePermissions;
use App\Filament\Actions\NewInspectionAction;
use App\Filament\Resources\Miscellaneouses\MiscellaneousResource;
use App\Filament\Resources\WorkLocations\Actions\ManageWorkLocationsAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewMiscellaneous extends ViewRecord
{
    use InteractsWithModulePagePermissions;

    protected static string $resource =
        MiscellaneousResource::class;

    public ?string $pregled = null;

    public function mount(
        int|string $record
    ): void {
        /*
         * Spremamo kontekst PRIJE Livewire/Filament
         * obrade stranice.
         */
        $pregled = request()->query('pregled');

        if (
            in_array(
                $pregled,
                ['isteklo', 'uskoro'],
                true
            )
        ) {
            $this->pregled = $pregled;
        }

        parent::mount($record);

        $this->redirectIfMissingModulePermission(
            'view'
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('qrCode')
                ->label('QR kod')
                ->icon('heroicon-o-qr-code')
                ->color('success')
                ->visible(
                    fn (): bool =>
                        ! $this
                            ->getRecord()
                            ->trashed()
                )
                ->url(
                    fn (): string =>
                        route(
                            'miscellaneous.qr.admin',
                            [
                                'miscellaneous' =>
                                    $this->getRecord(),
                            ]
                        )
                )
                ->openUrlInNewTab(),
            ManageWorkLocationsAction::make(
                $this->getRecord(),
                'miscellaneous'
            ),

            NewInspectionAction::make(
                $this->getRecord(),
                $this->pregled
            ),

            Action::make('editMiscellaneous')
                ->label('Uredi')
                ->icon(
                    'heroicon-o-pencil-square'
                )
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        ! $this
                            ->getRecord()
                            ->trashed()
                )
                ->action(function () {
                    if (
                        ! MiscellaneousResource
                            ::allowsModulePermission(
                                'update'
                            )
                    ) {
                        return;
                    }

                    $parameters = [
                        'record' =>
                            $this->getRecord(),
                    ];

                    /*
                     * Koristimo spremljeni Livewire property,
                     * a ne request()->query().
                     */
                    if (
                        in_array(
                            $this->pregled,
                            ['isteklo', 'uskoro'],
                            true
                        )
                    ) {
                        $parameters['pregled'] =
                            $this->pregled;
                    }

                    return redirect(
                        MiscellaneousResource::getUrl(
                            'edit',
                            $parameters
                        )
                    );
                }),
        ];
    }
}