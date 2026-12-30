<?php

namespace App\Services;

use App\Models\Chemical;
use App\Models\DocumentationItem;
use App\Models\Employee;
use App\Models\Fire;
use App\Models\Incident;
use App\Models\InspectionHistory;
use App\Models\InspectionFinding;
use App\Models\LearningMaterial;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\Observation;
use App\Models\PPEEquipment;
use App\Models\RiskAttachment;
use App\Models\User;
use App\Models\WorkLocation;
use App\Support\ObservationPhotoStorage;
use App\Support\InspectionFindingPhotoStorage;
use App\Support\InspectionHistoryAttachment;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class StorageQuotaService
{
    public function quotaMbForOwner(int $ownerId): int
    {
        $owner = User::find($ownerId);

        return (int) ($owner?->storage_quota_mb ?? 20480);
    }

    public function usedMbForOwner(int $ownerId): float
    {
        $bytes = 0;
        $countedFindingFiles = [];
        $countedDocumentAndChemicalFiles = [];

        $ownerUserIds = User::query()
            ->where('id', $ownerId)
            ->orWhere('parent_user_id', $ownerId)
            ->pluck('id')
            ->map(
                fn ($id) => (int) $id
            )
            ->toArray();

        /*
         * Polja čije datoteke ulaze u storage kvotu.
         */
        $tracked = [
            Machine::class => ['pdf'],
            Employee::class => ['pdf'],
            Fire::class => ['pdf'],
            Miscellaneous::class => ['pdf'],
            RiskAttachment::class => ['file_path'],
            DocumentationItem::class => ['prilozi'],
            Chemical::class => ['attachments'],
            WorkLocation::class => ['attachments'],
            Observation::class => ['picture_path'],
            InspectionFinding::class => ['photo_path'],

            /*
             * Incident datoteke od sada se spremaju
             * na local/private disk.
             *
             * Legacy datoteke mogu još biti na public disku,
             * pa ih niže podržavamo kao fallback.
             */
            Incident::class => [
                'image_path',
                'investigation_report',
            ],

            LearningMaterial::class => [
                'file_path',
                'files',
            ],

            PPEEquipment::class => ['attachments'],
        ];

        foreach (
            $tracked
            as $modelClass => $fields
        ) {
            if (! class_exists($modelClass)) {
                continue;
            }

            $model = new $modelClass();
            $table = $model->getTable();

            if (! Schema::hasTable($table)) {
                continue;
            }

            $query = $modelClass::query();

            if (
                in_array(
                    \Illuminate\Database\Eloquent\SoftDeletes::class,
                    class_uses_recursive($modelClass),
                    true
                )
            ) {
                $query->withTrashed();
            }

            if ($modelClass === InspectionFinding::class) {
                // Findings have no user_id; ownership comes from inspections.
                // Include soft-deleted parent inspections for storage accounting.
                if (! Schema::hasTable('inspections')) {
                    continue;
                }

                $query->whereHas('inspection', function ($q) use ($ownerId) {
                    $q->withTrashed()->where('user_id', $ownerId);
                });
            } elseif (
                $modelClass ===
                RiskAttachment::class
            ) {
                $query->whereHas(
                    'riskAssessment',
                    function ($q) use (
                        $ownerUserIds
                    ) {
                        $q->whereIn(
                            'user_id',
                            $ownerUserIds
                        );
                    }
                );
            } elseif (
                Schema::hasColumn(
                    $table,
                    'user_id'
                )
            ) {
                $query->whereIn(
                    'user_id',
                    $ownerUserIds
                );
            } else {
                continue;
            }

            $records = $query->get(
                $fields
            );

            foreach (
                $records
                as $record
            ) {
                foreach (
                    $fields
                    as $field
                ) {
                    $files =
                        $record->{$field};

                    if (blank($files)) {
                        continue;
                    }

                    if (is_string($files)) {
                        $decoded =
                            json_decode(
                                $files,
                                true
                            );

                        $files =
                            json_last_error()
                            === JSON_ERROR_NONE
                                ? $decoded
                                : [$files];
                    }

                    if (! is_array($files)) {
                        $files = [$files];
                    }

                    foreach (
                        $files
                        as $file
                    ) {
                        if (
                            ! is_string($file)
                            || blank($file)
                        ) {
                            continue;
                        }

                        /*
                        * Zapažanja:
                        * - privatni local disk ima prednost
                        * - postojeće public fotografije ostaju podržane
                        * - isti zapis ne brojimo dvaput ako postoje obje kopije
                        * - neispravne putanje odbacuje zajednički servis
                        */
                        if ($modelClass === InspectionFinding::class) {
                            $fullPath = InspectionFindingPhotoStorage::fullPath($file);

                            // One physical file counts once even if two findings refer to it.
                            if ($fullPath !== null && ! isset($countedFindingFiles[$fullPath])) {
                                $countedFindingFiles[$fullPath] = true;
                                $size = filesize($fullPath);

                                if ($size !== false) {
                                    $bytes += $size;
                                }
                            }

                            continue;
                        }

                        if ($modelClass === Observation::class) {
                            $fullPath = ObservationPhotoStorage::fullPath(
                                $file
                            );

                            if ($fullPath !== null) {
                                $size = filesize($fullPath);

                                if ($size !== false) {
                                    $bytes += $size;
                                }
                            }

                            continue;
                        }

                        $path = ltrim(
                            $file,
                            '/'
                        );

                                               /*
                         * Privatni prilozi Kemikalija i Dokumentacije.
                         *
                         * Normaliziramo putanju i sprječavamo
                         * višestruki obračun iste datoteke
                         * unutar organizacije.
                         */
                        if (
                            in_array(
                                $modelClass,
                                [
                                    Chemical::class,
                                    DocumentationItem::class,
                                ],
                                true
                            )
                        ) {
                            $path = ltrim(
                                str_replace(
                                    '\\',
                                    '/',
                                    trim($file)
                                ),
                                '/'
                            );

                            $path = preg_replace(
                                '#/+#',
                                '/',
                                $path
                            ) ?? $path;

                            /*
                             * Neispravne putanje ne obrađujemo.
                             */
                            if (
                                $path === ''
                                || str_contains($path, "\0")
                                || preg_match(
                                    '#(^|/)\.\.?(/|$)#',
                                    $path
                                ) === 1
                            ) {
                                continue;
                            }

                            if (
                                isset(
                                    $countedDocumentAndChemicalFiles[
                                        $path
                                    ]
                                )
                            ) {
                                continue;
                            }

                            $countedDocumentAndChemicalFiles[
                                $path
                            ] = true;
                        }
                        /*
                         * Privatne datoteke:
                         *
                         * - Incidenti
                         * - Prilozi procjene rizika
                         * - Kemikalije
                         * - Dokumentacija
                         *
                         * Novi prilozi:
                         * storage/app/private
                         *
                         * Legacy prilozi:
                         * storage/app/public
                         */
                        if (
                            in_array(
                                $modelClass,
                                [
                                    Incident::class,
                                    RiskAttachment::class,
                                    Chemical::class,
                                    DocumentationItem::class,
                                ],
                                true
                            )
                        ) {
                            if (
                                Storage::disk(
                                    'local'
                                )->exists(
                                    $path
                                )
                            ) {
                                $bytes +=
                                    Storage::disk(
                                        'local'
                                    )->size(
                                        $path
                                    );

                                continue;
                            }

                            if (
                                Storage::disk(
                                    'public'
                                )->exists(
                                    $path
                                )
                            ) {
                                $bytes +=
                                    Storage::disk(
                                        'public'
                                    )->size(
                                        $path
                                    );
                            }

                            continue;
                        }

                       /*
                        * Lokacije i radilišta:
                        *
                        * Svi prilozi novog modula spremaju se
                        * isključivo na privatni local disk.
                        *
                        * Ne koristimo public disk kao fallback.
                        */
                        if ($modelClass === WorkLocation::class) {

                            $pattern =
                                '/\Awork-locations\/'
                                . $ownerId
                                . '\/[1-9][0-9]*\/attachments\/'
                                . '[A-Za-z0-9][A-Za-z0-9._-]*\z/';

                            if (
                                preg_match($pattern, $path) === 1
                                && Storage::disk('local')->exists($path)
                            ) {
                                $bytes += Storage::disk('local')
                                    ->size($path);
                            }

                            continue;
                        }
                        /*
                         * Ostali postojeći moduli
                         * i dalje koriste public disk.
                         */
                        if (
                            Storage::disk(
                                'public'
                            )->exists(
                                $path
                            )
                        ) {
                            $bytes +=
                                Storage::disk(
                                    'public'
                                )->size(
                                    $path
                                );
                        }
                    }
                }
            }
        }

       /*
        * Povijesni prilozi radne opreme
        * i ostalih ispitivanja.
        */
        $bytes += $this->inspectionHistoryBytesForOwners(
            $ownerUserIds
        );

        return round(
            $bytes / 1024 / 1024,
            2
        );
    }

    /*
    * Obračun zauzeća prostora povijesnih
    * priloga radne opreme i ostalih ispitivanja.
    *
    * Ownership se određuje prema matičnom zapisu.
    */
    private function inspectionHistoryBytesForOwners(
        array $ownerUserIds
    ): int {
        if (
            $ownerUserIds === []
            || ! Schema::hasTable(
                'inspection_histories'
            )
        ) {
            return 0;
        }

        $bytes = 0;

        $countedPaths = [];

        $disk = Storage::disk('local');

        InspectionHistory::query()
            ->where(
                function ($query) use ($ownerUserIds) {
                    $query
                        ->whereHas(
                            'machine',
                            function ($parentQuery) use (
                                $ownerUserIds
                            ) {
                                $parentQuery->whereIn(
                                    'user_id',
                                    $ownerUserIds
                                );
                            }
                        )
                        ->orWhereHas(
                            'miscellaneous',
                            function ($parentQuery) use (
                                $ownerUserIds
                            ) {
                                $parentQuery->whereIn(
                                    'user_id',
                                    $ownerUserIds
                                );
                            }
                        );
                }
            )
            ->with([
                'machine:id,user_id',
                'miscellaneous:id,user_id',
            ])
            ->select([
                'id',
                'machine_id',
                'miscellaneous_id',
                'pdf',
            ])
            ->chunkById(
                100,
                function ($histories) use (
                    $ownerUserIds,
                    $disk,
                    &$bytes,
                    &$countedPaths
                ): void {
                    foreach ($histories as $history) {
                        /*
                        * Povijest mora pripadati točno
                        * jednom matičnom zapisu.
                        */
                        if (
                            ($history->machine_id === null)
                            ===
                            ($history->miscellaneous_id === null)
                        ) {
                            continue;
                        }

                        $record =
                            $history->machine_id !== null
                                ? $history->machine
                                : $history->miscellaneous;

                        if (
                            ! $record
                            || ! in_array(
                                (int) $record->user_id,
                                $ownerUserIds,
                                true
                            )
                        ) {
                            continue;
                        }

                        $files = $history->pdf ?? [];

                        if (! is_array($files)) {
                            continue;
                        }

                        foreach ($files as $file) {
                            if (
                                ! is_string($file)
                                || isset($countedPaths[$file])
                                || ! InspectionHistoryAttachment::matchesRecord(
                                    $file,
                                    $record
                                )
                            ) {
                                continue;
                            }

                            /*
                            * Ista fizička datoteka ne smije
                            * se višestruko obračunavati.
                            */
                            $countedPaths[$file] = true;

                            if ($disk->exists($file)) {
                                $bytes += $disk->size(
                                    $file
                                );
                            }
                        }
                    }
                }
            );

        return $bytes;
    }

    public function incomingMbFromState(
        mixed $state
    ): float {
        $bytes = 0;

        if (
            $state instanceof
            TemporaryUploadedFile
        ) {
            return round(
                $state->getSize()
                / 1024
                / 1024,
                2
            );
        }

        if (is_array($state)) {
            foreach (
                $state
                as $item
            ) {
                if (
                    $item instanceof
                    TemporaryUploadedFile
                ) {
                    $bytes +=
                        $item->getSize();
                }
            }
        }

        return round(
            $bytes / 1024 / 1024,
            2
        );
    }

    public function canUpload(
        mixed $state,
        int $ownerId
    ): bool {
        $quotaMb =
            $this->quotaMbForOwner(
                $ownerId
            );

        if ($quotaMb <= 0) {
            return true;
        }

        return (
            $this->usedMbForOwner(
                $ownerId
            )
            + $this->incomingMbFromState(
                $state
            )
        ) <= $quotaMb;
    }

    public function usagePercent(
        int $ownerId
    ): float {
        $quotaMb =
            $this->quotaMbForOwner(
                $ownerId
            );

        if ($quotaMb <= 0) {
            return 0;
        }

        return min(
            100,
            round(
                (
                    $this->usedMbForOwner(
                        $ownerId
                    )
                    / $quotaMb
                ) * 100,
                1
            )
        );
    }

    public function usageText(
        int $ownerId
    ): string {
        $usedMb =
            $this->usedMbForOwner(
                $ownerId
            );

        $quotaMb =
            $this->quotaMbForOwner(
                $ownerId
            );

        if ($usedMb < 1024) {
            return
                round(
                    $usedMb,
                    2
                )
                . ' MB / '
                . round(
                    $quotaMb / 1024,
                    2
                )
                . ' GB';
        }

        return
            round(
                $usedMb / 1024,
                2
            )
            . ' GB / '
            . round(
                $quotaMb / 1024,
                2
            )
            . ' GB';
    }

    public function remainingText(
        int $ownerId
    ): string {
        $remainingMb = max(
            0,
            $this->quotaMbForOwner(
                $ownerId
            )
            - $this->usedMbForOwner(
                $ownerId
            )
        );

        return
            round(
                $remainingMb / 1024,
                2
            )
            . ' GB';
    }
}