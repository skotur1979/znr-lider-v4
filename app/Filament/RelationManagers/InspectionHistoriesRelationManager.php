<?php

namespace App\Filament\RelationManagers;

use App\Filament\Resources\Machines\MachineResource;
use App\Filament\Resources\Machines\Pages\ViewMachine;
use App\Filament\Resources\Miscellaneouses\MiscellaneousResource;
use App\Filament\Resources\Miscellaneouses\Pages\ViewMiscellaneous;
use App\Models\InspectionHistory;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\User;
use App\Support\InspectionHistoryAttachment;
use App\Support\SecureFilePreview;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class InspectionHistoriesRelationManager extends RelationManager
{
    protected static string $relationship =
        'inspectionHistories';

    protected static ?string $title =
        'Povijest ispitivanja';

    /*
     * Povijest je dostupna isključivo
     * na stranicama pregleda.
     */
    public static function canViewForRecord(
        Model $ownerRecord,
        string $pageClass
    ): bool {
        $validPage =
            (
                $ownerRecord instanceof Machine
                && $pageClass === ViewMachine::class
            )
            ||
            (
                $ownerRecord instanceof Miscellaneous
                && $pageClass === ViewMiscellaneous::class
            );

        if (! $validPage) {
            return false;
        }

        return self::canViewHistory(
            $ownerRecord
        );
    }

    /*
     * Povijesni zapisi nisu dostupni
     * za izravno uređivanje ili brisanje.
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $ownerRecord = $this->getOwnerRecord();

        /*
         * Dodatna autorizacija prije
         * dohvaćanja povijesnih zapisa.
         */
        abort_unless(
            self::canViewHistory(
                $ownerRecord
            ),
            403
        );

        $otherForeignKey =
            $ownerRecord instanceof Machine
                ? 'miscellaneous_id'
                : 'machine_id';

        return $table

            /*
             * Dohvaćaju se isključivo povijesni
             * zapisi odgovarajućeg matičnog zapisa.
             *
             * Dodatno isključujemo eventualne
             * neispravne zapise s dvije veze.
             */
            ->modifyQueryUsing(
                fn (Builder $query): Builder =>
                    $query
                        ->reorder()
                        ->whereNull($otherForeignKey)
            )

            ->columns([
                TextColumn::make(
                    'examination_valid_from'
                )
                    ->label('Vrijedilo od')
                    ->date('d.m.Y.')
                    ->placeholder('–')
                    ->sortable()
                    ->alignment(
                        Alignment::Center
                    ),

                TextColumn::make(
                    'examination_valid_until'
                )
                    ->label('Vrijedilo do')
                    ->date('d.m.Y.')
                    ->placeholder('–')
                    ->sortable()
                    ->alignment(
                        Alignment::Center
                    ),

                TextColumn::make('examiner')
                    ->label('Ispitao')
                    ->placeholder('–')
                    ->searchable()
                    ->wrap()
                    ->toggleable(),

                TextColumn::make('report_number')
                    ->label('Broj izvještaja')
                    ->placeholder('–')
                    ->searchable()
                    ->wrap()
                    ->toggleable(),

                TextColumn::make('remark')
                    ->label('Napomena')
                    ->placeholder('–')
                    ->limit(100)
                    ->wrap()
                    ->tooltip(
                        fn (
                            InspectionHistory $record
                        ): ?string =>
                            $record->remark
                    )
                    ->toggleable(),

                TextColumn::make('pdf')
                    ->label('Prilozi')
                    ->alignment(
                        Alignment::Center
                    )
                    ->html()
                    ->wrap()
                    ->state(
                        fn (
                            InspectionHistory $record
                        ): string =>
                            self::attachmentLinks(
                                $record,
                                $ownerRecord
                            )
                    ),

                TextColumn::make('created_at')
                    ->label('Arhivirano')
                    ->dateTime('d.m.Y. H:i')
                    ->timezone('Europe/Zagreb')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make(
                    'archivedBy.name'
                )
                    ->label('Arhivirao')
                    ->placeholder('–')
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),
            ])

            /*
             * Najnovije arhivirano ispitivanje
             * prikazujemo prvo.
             */
            ->defaultSort(
                'created_at',
                'desc'
            )

            ->paginated([
                5,
                10,
                25,
                50,
            ])

            ->defaultPaginationPageOption(10)

            /*
             * Povijest se ne može ručno
             * dodavati, uređivati ili brisati.
             */
            ->headerActions([])

            ->recordActions([])

            ->toolbarActions([])

            ->emptyStateHeading(
                'Nema prethodnih ispitivanja'
            )

            ->emptyStateDescription(
                'Prethodna ispitivanja prikazat će se '
                . 'nakon spremanja novog ispitivanja.'
            );
    }

    /*
     * Provjera korisničkih prava i vlasništva
     * matičnog zapisa.
     */
    private static function canViewHistory(
        Model $ownerRecord
    ): bool {
        $user = Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        if ($ownerRecord instanceof Machine) {
            $resource = MachineResource::class;

        } elseif (
            $ownerRecord instanceof Miscellaneous
        ) {
            $resource =
                MiscellaneousResource::class;

        } else {
            return false;
        }

        /*
         * Potrebno je pravo pregleda
         * odgovarajućeg modula.
         */
        if (
            ! $resource::allowsModulePermission(
                'view'
            )
        ) {
            return false;
        }

        /*
         * Koristimo postojeći tenant-scope
         * matičnog Filament resursa.
         *
         * Ne oslanjamo se isključivo na model
         * dohvaćen kroz Livewire komponentu.
         */
        $current = $resource::getEloquentQuery()
            ->whereKey(
                $ownerRecord->getKey()
            )
            ->first();

        if ($current === null) {
            return false;
        }

        if (! $user->isSuperAdmin()) {
            if (
                (int) $current->user_id <= 0

                || (int) $current->user_id
                    !== (int) $user->ownerId()
            ) {
                return false;
            }
        }

        /*
         * Zadržavamo postojeću autorizaciju
         * pregleda matičnog zapisa.
         */
        return $resource::canView(
            $current
        );
    }

    /*
     * Prikaz sigurnih poveznica za
     * privatne povijesne priloge.
     */
    private static function attachmentLinks(
        InspectionHistory $history,
        Machine|Miscellaneous $ownerRecord
    ): string {
        $files = $history->pdf ?? [];

        if (
            ! is_array($files)
            || $files === []
        ) {
            return
                '<span style="color:#6b7280;">0</span>';
        }

        $links = [];

        foreach (
            array_values($files)
            as $index => $file
        ) {
            /*
             * Putanja mora pripadati točno
             * ovom matičnom zapisu.
             */
            if (
                ! is_string($file)
                || ! InspectionHistoryAttachment::matchesRecord(
                    $file,
                    $ownerRecord
                )
            ) {
                $links[] =
                    '<span title="Nedopuštena putanja priloga" '
                    . 'style="color:#dc2626;">–</span>';

                continue;
            }

            $number = $index + 1;

            $name = e(
                basename($file)
            );

            /*
             * Ako datoteka fizički nedostaje,
             * prikazujemo oznaku bez poveznice.
             */
            if (
                ! Storage::disk('local')
                    ->exists($file)
            ) {
                $links[] =
                    '<span title="Prilog nedostaje: '
                    . $name
                    . '" style="color:#dc2626;">'
                    . $number
                    . '</span>';

                continue;
            }

            /*
             * Povijesni prilozi koriste
             * postojeći potpisani preview URL
             * s privatnim local diskom.
             */
            $url = SecureFilePreview::url(
                $file,
                30,
                'local'
            );

            if (blank($url)) {
                $links[] =
                    '<span title="Prilog nedostupan" '
                    . 'style="color:#6b7280;">'
                    . $number
                    . '</span>';

                continue;
            }

            /*
             * Zadržavamo način prikaza priloga
             * pomoću numeriranih poveznica.
             */
            $links[] =
                '<a href="'
                . e($url)
                . '" target="_blank" '
                . 'rel="noopener noreferrer" '
                . 'title="'
                . $name
                . '" style="'
                . 'display:inline-flex;'
                . 'align-items:center;'
                . 'justify-content:center;'
                . 'min-width:28px;'
                . 'height:24px;'
                . 'padding:0 8px;'
                . 'margin:1px 2px;'
                . 'border-radius:7px;'
                . 'background:rgba(59,130,246,.15);'
                . 'border:1px solid rgba(59,130,246,.35);'
                . 'color:#3b82f6;'
                . 'font-weight:600;'
                . '">'
                . $number
                . '</a>';
        }

        if ($links === []) {
            return
                '<span style="color:#6b7280;">0</span>';
        }

        return implode(
            ' ',
            $links
        );
    }
}