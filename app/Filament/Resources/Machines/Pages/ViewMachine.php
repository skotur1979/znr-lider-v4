<?php

namespace App\Filament\Resources\Machines\Pages;

use App\Filament\Actions\NewInspectionAction;
use App\Filament\Resources\Machines\MachineResource;
use App\Filament\Resources\WorkLocations\Actions\ManageWorkLocationsAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewMachine extends ViewRecord
{
    protected static string $resource = MachineResource::class;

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

        if (
            ! MachineResource::ensureModulePermission(
                'view'
            )
        ) {
            $this->redirect(
                MachineResource::getUrl('index'),
                navigate: true
            );
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('machineQr')
                ->label('QR kod')
                ->icon(
                    'heroicon-o-qr-code'
                )
                ->color('success')
                ->url(
                    fn (): string =>
                        route(
                            'machine.qr.admin',
                            [
                                'machine' =>
                                    $this->getRecord(),
                            ]
                        )
                )
                ->openUrlInNewTab(),

            ManageWorkLocationsAction::make(
                $this->getRecord(),
                'machines'
            ),

            NewInspectionAction::make(
                $this->getRecord(),
                $this->pregled
            ),

            Action::make('editMachine')
                ->label('Uredi')
                ->icon(
                    'heroicon-o-pencil-square'
                )
                ->color('warning')
                ->action(function () {
                    if (
                        ! MachineResource::
                            ensureModulePermission(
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
                        MachineResource::getUrl(
                            'edit',
                            $parameters
                        )
                    );
                }),
        ];
    }
}