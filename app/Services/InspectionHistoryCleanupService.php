<?php

namespace App\Services;

use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Support\InspectionHistoryAttachment;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class InspectionHistoryCleanupService
{
    /*
     * Priprema brisanje povijesnih priloga
     * prilikom trajnog brisanja matičnog zapisa.
     *
     * Fizičke datoteke uklanjamo isključivo
     * nakon uspješnog završetka DB transakcije.
     */
    public function scheduleForForceDeletion(
        Machine|Miscellaneous $record
    ): void {
        /*
         * Kod običnog SoftDelete brisanja
         * povijesni prilozi ostaju netaknuti.
         */
        if (! $record->isForceDeleting()) {
            return;
        }

        $connection = $record->getConnection();

        /*
         * Brisanje se mora izvršavati unutar
         * postojeće transakcijske logike.
         */
        if ($connection->transactionLevel() <= 0) {
            throw new RuntimeException(
                'Trajno brisanje povijesti zahtijeva aktivnu transakciju baze.'
            );
        }

        $otherForeignKey =
            $record instanceof Machine
                ? 'miscellaneous_id'
                : 'machine_id';

        $paths = [];

        /*
         * Putanje moramo dohvatiti prije brisanja,
         * jer će povezane povijesne zapise
         * ukloniti DELETE CASCADE.
         */
        $histories = $record
            ->inspectionHistories()
            ->whereNull($otherForeignKey)
            ->get(['pdf']);

        foreach ($histories as $history) {
            $files = $history->pdf ?? [];

            if (! is_array($files)) {
                continue;
            }

            foreach ($files as $file) {
                if (
                    ! is_string($file)
                    || ! InspectionHistoryAttachment::matchesRecord(
                        $file,
                        $record
                    )
                ) {
                    continue;
                }

                /*
                 * Sprječavamo višestruko brisanje
                 * iste fizičke datoteke.
                 */
                $paths[$file] = true;
            }
        }

        if ($paths === []) {
            return;
        }

        $filesToDelete = array_keys(
            $paths
        );

        $recordId = $record->getKey();

        $table = $record->getTable();

        $keyName = $record->getKeyName();

        /*
         * Fizičko brisanje tek nakon COMMIT-a.
         *
         * Ako se transakcija poništi, povijesne
         * datoteke ostaju sačuvane.
         */
        $connection->afterCommit(
            function () use (
                $connection,
                $filesToDelete,
                $recordId,
                $table,
                $keyName
            ): void {
                try {
                    /*
                     * Dodatna sigurnosna provjera.
                     *
                     * Ako matični zapis još postoji,
                     * ne smijemo brisati njegove priloge.
                     */
                    $recordStillExists =
                        $connection
                            ->table($table)
                            ->where(
                                $keyName,
                                $recordId
                            )
                            ->exists();

                    if ($recordStillExists) {
                        return;
                    }

                    foreach ($filesToDelete as $path) {
                        try {
                            /*
                             * Ako neki drugi povijesni zapis
                             * još referencira istu datoteku,
                             * datoteku ne brišemo.
                             */
                            $stillReferenced =
                                $connection
                                    ->table(
                                        'inspection_histories'
                                    )
                                    ->whereJsonContains(
                                        'pdf',
                                        $path
                                    )
                                    ->exists();

                            if ($stillReferenced) {
                                continue;
                            }

                            $this->deletePrivateFile(
                                $path
                            );
                        } catch (Throwable $exception) {
                            /*
                             * Greška pojedinačne datoteke
                             * ne zaustavlja čišćenje ostalih.
                             */
                            report($exception);
                        }
                    }
                } catch (Throwable $exception) {
                    /*
                     * DB transakcija je već završena.
                     * Grešku čišćenja evidentiramo.
                     */
                    report($exception);
                }
            }
        );
    }

    /*
     * Sigurno brisanje isključivo
     * privatnog povijesnog priloga.
     */
    private function deletePrivateFile(
        string $path
    ): void {
        /*
         * Dopuštamo samo putanje koje pripadaju
         * strukturi povijesnih priloga.
         */
        if (
            InspectionHistoryAttachment::parsePath(
                $path
            ) === null
        ) {
            throw new RuntimeException(
                'Nedopuštena putanja povijesnog priloga.'
            );
        }

        $disk = Storage::disk('local');

        /*
         * Ako datoteka više ne postoji,
         * nema potrebe za dodatnim brisanjem.
         */
        if (! $disk->exists($path)) {
            return;
        }

        $root = realpath(
            $disk->path('')
        );

        $resolvedPath = realpath(
            $disk->path($path)
        );

        if (
            $root === false
            || $resolvedPath === false
            || ! is_file($resolvedPath)
        ) {
            throw new RuntimeException(
                'Nije moguće potvrditi fizičku putanju povijesnog priloga.'
            );
        }

        /*
         * Stvarna putanja mora odgovarati
         * točno očekivanoj privatnoj putanji.
         *
         * Ne dopuštamo brisanje preko simboličkih
         * poveznica koje vode na druge datoteke.
         */
        $expectedPath =
            rtrim(
                str_replace('\\', '/', $root),
                '/'
            )
            . '/'
            . $path;

        $normalizedResolvedPath =
            str_replace(
                '\\',
                '/',
                $resolvedPath
            );

        if (
            $normalizedResolvedPath
                !== $expectedPath
        ) {
            throw new RuntimeException(
                'Nedopuštena fizička putanja povijesnog priloga.'
            );
        }

        if (! $disk->delete($path)) {
            throw new RuntimeException(
                'Brisanje povijesnog priloga nije uspjelo: '
                . $path
            );
        }
    }
}