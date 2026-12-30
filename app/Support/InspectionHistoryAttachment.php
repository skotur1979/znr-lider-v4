<?php

namespace App\Support;

use App\Models\InspectionHistory;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\User;

class InspectionHistoryAttachment
{
    /*
     * Provjera strukture putanje povijesnog priloga.
     *
     * inspection-histories/
     * owner_id/
     * module/
     * record_id/
     * UUID ispitivanja/
     * UUID priloga/
     * naziv datoteke
     */
    public static function parsePath(
        string $file
    ): ?array {
        $uuidPattern =
            '[0-9a-f]{8}-'
            . '[0-9a-f]{4}-'
            . '[0-9a-f]{4}-'
            . '[0-9a-f]{4}-'
            . '[0-9a-f]{12}';

        $pattern =
            '#\Ainspection-histories/'
            . '([1-9][0-9]*)/'
            . '(machines|miscellaneous)/'
            . '([1-9][0-9]*)/'
            . $uuidPattern . '/'
            . $uuidPattern . '/'
            . '[A-Za-z0-9][A-Za-z0-9._-]*'
            . '\.[A-Za-z0-9]{1,10}\z#';

        if (
            preg_match(
                $pattern,
                $file,
                $matches
            ) !== 1
        ) {
            return null;
        }

        $ownerId = filter_var(
            $matches[1],
            FILTER_VALIDATE_INT
        );

        $recordId = filter_var(
            $matches[3],
            FILTER_VALIDATE_INT
        );

        if (
            $ownerId === false
            || $recordId === false
            || $ownerId <= 0
            || $recordId <= 0
        ) {
            return null;
        }

        return [
            'owner_id' => $ownerId,
            'module' => $matches[2],
            'record_id' => $recordId,
        ];
    }

    /*
     * Provjera pripada li putanja konkretnom
     * matičnom zapisu i njegovoj organizaciji.
     */
    public static function matchesRecord(
        string $file,
        Machine|Miscellaneous $record
    ): bool {
        $parsed = self::parsePath(
            $file
        );

        if ($parsed === null) {
            return false;
        }

        $module = $record instanceof Machine
            ? 'machines'
            : 'miscellaneous';

        return
            $parsed['owner_id']
                === (int) $record->user_id

            && $parsed['module']
                === $module

            && $parsed['record_id']
                === (int) $record->getKey();
    }

    /*
     * Potpuna autorizacija pregleda
     * povijesnog priloga.
     */
    public static function authorizePreview(
        User $user,
        string $file,
        string $disk
    ): void {
        /*
         * Povijesni prilozi dostupni su
         * isključivo na privatnom disku.
         */
        abort_unless(
            $disk === 'local',
            403
        );

        $parsed = self::parsePath(
            $file
        );

        abort_unless(
            $parsed !== null,
            403
        );

        $isMachine =
            $parsed['module'] === 'machines';

        $model = $isMachine
            ? Machine::class
            : Miscellaneous::class;

        /*
         * Povijest zadržavamo i kod deaktiviranih
         * matičnih zapisa.
         */
        $record = $model::withTrashed()
            ->whereKey(
                $parsed['record_id']
            )
            ->where(
                'user_id',
                $parsed['owner_id']
            )
            ->firstOrFail();

        /*
         * Tenant izolacija i pravo pregleda
         * odgovarajućeg modula.
         */
        if (! $user->isSuperAdmin()) {
            abort_unless(
                (int) $record->user_id
                    === (int) $user->ownerId()

                && $user->canViewModuleRecords(
                    $parsed['module']
                ),
                403
            );
        }

        /*
         * Putanja mora pripadati točno
         * ovom matičnom zapisu.
         */
        abort_unless(
            self::matchesRecord(
                $file,
                $record
            ),
            403
        );

        $foreignKey = $isMachine
            ? 'machine_id'
            : 'miscellaneous_id';

        $otherForeignKey = $isMachine
            ? 'miscellaneous_id'
            : 'machine_id';

        /*
         * Nije dovoljno da datoteka fizički postoji.
         *
         * Mora biti evidentirana u povijesti
         * konkretnog ispitivanja.
         */
        $exists = InspectionHistory::query()
            ->where(
                $foreignKey,
                $record->getKey()
            )
            ->whereNull(
                $otherForeignKey
            )
            ->whereJsonContains(
                'pdf',
                $file
            )
            ->get(['pdf'])
            ->contains(
                static fn (
                    InspectionHistory $history
                ): bool =>
                    is_array($history->pdf)
                    && in_array(
                        $file,
                        $history->pdf,
                        true
                    )
            );

        abort_unless(
            $exists,
            403
        );
    }
}