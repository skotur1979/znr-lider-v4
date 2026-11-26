<?php

namespace App\Filament\Resources\Observations\Pages;

use App\Filament\Concerns\InteractsWithModulePagePermissions;
use App\Filament\Resources\Observations\ObservationResource;
use App\Models\Observation;
use App\Support\ObservationPhotoStorage;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Storage;

class EditObservation extends EditRecord
{
    use InteractsWithModulePagePermissions;

    protected static string $resource =
        ObservationResource::class;

    public ?string $pregled = null;

    /*
     * Put stare slike prije spremanja.
     *
     * Koristimo ga nakon uspješnog savea kako
     * bismo uklonili staru fizičku datoteku
     * ako ju je zamijenila nova fotografija.
     */
    protected ?string $oldPicturePath = null;

    public function mount(
        int|string $record
    ): void {
        /*
         * Spremamo kontekst dashboard pregleda
         * prije parent::mount().
         */
        $pregled = request()->query('pregled');

        if (
            in_array(
                $pregled,
                [
                    'isteklo',
                    'uskoro',
                ],
                true
            )
        ) {
            $this->pregled = $pregled;
        }

        /*
         * Filament zatim učitava stvarni
         * Observation model.
         */
        parent::mount($record);

        $this->redirectIfMissingModulePermission(
            'update'
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make()
                ->label('Prikaži'),

            DeleteAction::make()
                ->label('Deaktiviraj')
                ->requiresConfirmation()
                ->before(
                    ObservationResource
                        ::beforeModulePermission(
                            'delete'
                        )
                ),
        ];
    }

    protected function getFormContentGrid(): ?array
    {
        return [
            'default' => 1,
            'lg' => 1,
        ];
    }

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }

    protected function beforeSave(): void
    {
        $this->haltIfMissingModulePermission(
            'update'
        );
    }

    protected function mutateFormDataBeforeSave(
        array $data
    ): array {
        /*
        |--------------------------------------------------------------------------
        | Ownership
        |--------------------------------------------------------------------------
        |
        | Ownership zapažanja nikada se ne mijenja kroz edit.
        |
        | user_id dolazi iz skrivenog polja forme i zato ga
        | ne prihvaćamo iz browsera.
        |
        */

        unset($data['user_id']);

        /*
        |--------------------------------------------------------------------------
        | Stara fotografija
        |--------------------------------------------------------------------------
        */

        $this->oldPicturePath =
            filled(
                $this->record->picture_path
            )
                ? (string)
                    $this->record->picture_path
                : null;

        /*
        |--------------------------------------------------------------------------
        | Nova fotografija snimljena kamerom
        |--------------------------------------------------------------------------
        |
        | Ako je korisnik fotografirao novu sliku,
        | ona postaje nova picture_path vrijednost.
        |
        | Postojeća slika u bazi time se zamjenjuje.
        |
        */

        if (
            ! empty(
                $data['camera_picture']
                ?? null
            )
        ) {
            $data['picture_path'] =
                $data['camera_picture'];
        }

        /*
         * Pomoćno polje ne postoji
         * u observations tablici.
         */
        unset(
            $data['camera_picture']
        );

        /*
        |--------------------------------------------------------------------------
        | Zadane vrijednosti
        |--------------------------------------------------------------------------
        */

        if (
            blank(
                $data['priority']
                ?? null
            )
        ) {
            $data['priority'] =
                'medium';
        }

        if (
            blank(
                $data['status']
                ?? null
            )
        ) {
            $data['status'] =
                'Not started';
        }

        /*
        |--------------------------------------------------------------------------
        | E-mail adrese
        |--------------------------------------------------------------------------
        |
        | Adrese se samo spremaju uz zapažanje.
        |
        | Uređivanje ili zatvaranje zapažanja više
        | ne šalje automatsku e-mail obavijest.
        |
        | E-mail se šalje isključivo ručno kroz
        | akciju "Pošalji zapažanje / podsjetnik".
        |
        */

        $data['notification_emails'] =
            collect(
                $data[
                    'notification_emails'
                ] ?? []
            )
                ->map(
                    fn ($email): string =>
                        trim(
                            (string) $email
                        )
                )
                ->filter()
                ->unique()
                ->values()
                ->all();

        return $data;
    }

    protected function afterSave(): void
    {
        /*
        * Sigurna obrada stare fotografije nakon spremanja.
        *
        * Tijekom migracije ne brišemo fotografije koje
        * već imaju privatnu kopiju.
        */

        $oldPath = ObservationPhotoStorage::relativePath(
            $this->oldPicturePath
        );

        $newPath = ObservationPhotoStorage::relativePath(
            $this->record->picture_path
        );

        // Nema stare valjane fotografije ili se nije promijenila.
        if ($oldPath === null || $oldPath === $newPath) {
            return;
        }

        /*
        * Provjera svih organizacija i soft-deleted zapisa.
        * Datoteku ne smijemo obrisati ako je još koristi
        * bilo koje drugo zapažanje.
        */
        $isStillReferenced = Observation::withTrashed()
            ->whereIn('picture_path', [
                $oldPath,
                'storage/' . $oldPath,
                '/storage/' . $oldPath,
            ])
            ->exists();

        if ($isStillReferenced) {
            return;
        }

        /*
        * Privremena zaštita tijekom migracije:
        * ako smo fotografiju već kopirali na private disk,
        * čuvamo i njezin javni original do završne provjere.
        */
        if (Storage::disk('local')->exists($oldPath)) {
            return;
        }

        /*
        * U ovoj fazi čistimo samo zamijenjenu datoteku
        * koja je isključivo na javnom disku i više
        * nije referencirana u observations tablici.
        */
        Storage::disk('public')->delete($oldPath);
    }

    protected function getRedirectUrl(): string
    {
        /*
         * Ako smo došli iz dashboard pregleda
         * Isteklo ili Uskoro, nakon spremanja
         * vraćamo se na isti filtrirani popis.
         */
        if (
            in_array(
                $this->pregled,
                [
                    'isteklo',
                    'uskoro',
                ],
                true
            )
        ) {
            return static::getResource()::getUrl(
                'index',
                [
                    'pregled' =>
                        $this->pregled,
                ]
            );
        }

        /*
         * Kod normalnog ulaska u modul
         * zadržavamo postojeće ponašanje.
         */
        return $this->previousUrl
            ?? static::getResource()::getUrl(
                'index'
            );
    }
}