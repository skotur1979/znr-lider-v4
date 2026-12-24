<?php

namespace App\Filament\Resources\WorkTasks\Pages;

use App\Filament\Resources\WorkTasks\WorkTaskResource;
use App\Models\WorkTask;
use App\Services\ActivityLogger;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EditWorkTask extends EditRecord
{
    protected static string $resource =
        WorkTaskResource::class;

    public function mount(
        int|string $record
    ): void {
        /*
         * Resource query već primjenjuje:
         *
         * - organizaciju
         * - privatnu / organizacijsku vidljivost
         */
        parent::mount($record);

        if (
            ! WorkTaskResource::canManageTask(
                $this->getRecord()
            )
        ) {
            abort(403);
        }
    }

    protected function beforeSave(): void
    {
        if (
            ! WorkTaskResource::canManageTask(
                $this->getRecord()
            )
        ) {
            $this->halt();

            abort(403);
        }
    }

    protected function mutateFormDataBeforeSave(
        array $data
    ): array {
        $user =
            Auth::user();

        abort_unless(
            $user,
            403
        );

        /*
        * Organizacija se nikada ne mijenja.
        */
        $data['user_id'] =
            $this->record
                ->user_id;

        $createdBy =
            (int) (
                $this->record
                    ->created_by_user_id
                ?? 0
            );

        /*
        |--------------------------------------------------------------------------
        | POSTOJEĆI AUTOR
        |--------------------------------------------------------------------------
        */

        if ($createdBy > 0) {
            $data[
                'created_by_user_id'
            ] =
                $createdBy;

            /*
            * Samo autor smije promijeniti
            * privatno / organizacija.
            */
            if (
                $createdBy
                !==
                (int) $user->id
            ) {
                $data[
                    'is_shared_with_organization'
                ] =
                    (bool)
                    $this->record
                        ->is_shared_with_organization;
            } else {
                $data[
                    'is_shared_with_organization'
                ] =
                    (bool) (
                        $data[
                            'is_shared_with_organization'
                        ]
                        ?? false
                    );
            }

            return $data;
        }

        /*
        |--------------------------------------------------------------------------
        | LEGACY ZADATAK BEZ AUTORA
        |--------------------------------------------------------------------------
        |
        | Stari zadaci napravljeni kroz kalendar
        | nemaju created_by_user_id.
        |
        | Glavni korisnik organizacije može ga
        | preuzeti i definirati vidljivost.
        |
        */

        if (
            (int) $user->id
            ===
            (int) $user->ownerId()
        ) {
            $data[
                'created_by_user_id'
            ] =
                $user->id;

            $data[
                'is_shared_with_organization'
            ] =
                (bool) (
                    $data[
                        'is_shared_with_organization'
                    ]
                    ?? false
                );

            return $data;
        }

        /*
        * Podkorisnik ne može preuzeti
        * stari legacy zadatak.
        */
        $data[
            'created_by_user_id'
        ] =
            null;

        $data[
            'is_shared_with_organization'
        ] =
            (bool)
            $this->record
                ->is_shared_with_organization;

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            /*
             * Zatvaranje radnog zadatka.
             */
            Action::make('close')
                ->label('Zatvori zadatak')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(
                    fn (): bool =>
                        ! $this->getRecord()->is_done
                        && $this->canChangeTaskStatus(
                            $this->getRecord()
                        )
                )
                ->requiresConfirmation()
                ->modalHeading(
                    'Zatvaranje radnog zadatka'
                )
                ->modalDescription(
                    'Radni zadatak bit će označen kao završen. '
                    . 'Datum završetka evidentirat će se automatski. '
                    . 'Nespremljene izmjene obrasca neće biti spremljene.'
                )
                ->modalSubmitActionLabel(
                    'Zatvori zadatak'
                )
                ->action(
                    fn () =>
                        $this->changeCompletionStatus(
                            true
                        )
                ),

            /*
             * Ponovno otvaranje radnog zadatka.
             */
            Action::make('reopen')
                ->label('Vrati u otvorene')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        (bool) $this->getRecord()->is_done
                        && $this->canChangeTaskStatus(
                            $this->getRecord()
                        )
                )
                ->requiresConfirmation()
                ->modalHeading(
                    'Ponovno otvaranje radnog zadatka'
                )
                ->modalDescription(
                    'Radni zadatak ponovno će biti označen kao otvoren. '
                    . 'Postojeći datum završetka bit će uklonjen. '
                    . 'Nespremljene izmjene obrasca neće biti spremljene.'
                )
                ->modalSubmitActionLabel(
                    'Vrati u otvorene'
                )
                ->action(
                    fn () =>
                        $this->changeCompletionStatus(
                            false
                        )
                ),

            DeleteAction::make()
                ->label('Obriši')
                ->requiresConfirmation()
                ->visible(
                    fn (): bool =>
                        WorkTaskResource::canManageTask(
                            $this->getRecord()
                        )
                ),
        ];
    }

    /**
     * Provjera ovlasti za promjenu statusa.
     */
    protected function canChangeTaskStatus(
        WorkTask $record
    ): bool {
        return WorkTaskResource::canManageTask(
            $record
        )
            && WorkTaskResource::canEdit(
                $record
            );
    }

    /**
     * Zatvaranje ili ponovno otvaranje zadatka.
     *
     * Koristi ista polja i evidentiranje
     * aktivnosti kao postojeći modul Radni zadaci.
     */
    protected function changeCompletionStatus(
        bool $completed
    ): void {
        abort_unless(
            $this->canChangeTaskStatus(
                $this->getRecord()
            ),
            403
        );

        $changed = DB::transaction(
            function () use (
                $completed
            ): bool {
                /*
                 * Ponovno dohvaćanje aktualnog zapisa
                 * uz postojeće organizacijske scopeove.
                 */
                $record =
                    WorkTaskResource::getEloquentQuery()
                        ->whereKey(
                            $this->getRecord()->getKey()
                        )
                        ->lockForUpdate()
                        ->firstOrFail();

                /*
                 * Serverska provjera aktualnih ovlasti.
                 */
                abort_unless(
                    $this->canChangeTaskStatus(
                        $record
                    ),
                    403
                );

                /*
                 * Ako je status već promijenjen,
                 * ne mijenjamo datum završetka
                 * niti stvaramo dvostruki log.
                 */
                if (
                    (bool) $record->is_done
                    === $completed
                ) {
                    return false;
                }

                $record->update([
                    'is_done' => $completed,

                    'completed_at' =>
                        $completed
                            ? now()
                            : null,
                ]);

                if ($completed) {
                    ActivityLogger::status(
                        module:
                            'Radni zadaci',

                        title:
                            'Radni zadatak zatvoren',

                        description:
                            'Zatvoren je radni zadatak: '
                            . $record->title,

                        record: $record,
                    );
                } else {
                    ActivityLogger::status(
                        module:
                            'Radni zadaci',

                        title:
                            'Radni zadatak vraćen u otvorene',

                        description:
                            'Radni zadatak je vraćen u otvorene: '
                            . $record->title,

                        record: $record,
                    );
                }

                return true;
            }
        );

        if ($changed) {
            Notification::make()
                ->title(
                    $completed
                        ? 'Radni zadatak je zatvoren.'
                        : 'Radni zadatak je vraćen u otvorene.'
                )
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title(
                    $completed
                        ? 'Radni zadatak je već zatvoren.'
                        : 'Radni zadatak je već otvoren.'
                )
                ->info()
                ->send();
        }

        /*
         * Povratak na prethodnu stranicu
         * prema postojećoj logici preusmjeravanja.
         */
        $this->redirect(
            $this->getRedirectUrl()
        );
    }

    protected function getRedirectUrl(): string
    {
        return $this->previousUrl
            ?? static::getResource()::getUrl(
                'index'
            );
    }
}