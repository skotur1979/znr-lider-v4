<?php

namespace App\Models\Concerns;

use RuntimeException;
use Throwable;

trait HasTransactionalWorkLocationDeletion
{
    /*
    |--------------------------------------------------------------------------
    | Transactional resource deletion
    |--------------------------------------------------------------------------
    |
    | Brisanje maticnog resursa i zakljucivanje njegovih
    | dodjela lokacijama izvrsavaju se unutar iste
    | transakcije baze podataka.
    |
    | Postojeci Eloquent dogadaji ostaju aktivni.
    |
    */

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }

        $connection = $this->getConnection();

        $transactionLevel =
            $connection->transactionLevel();

        $ownerId = (int) $this->getRawOriginal(
            'user_id'
        );

        $connection->beginTransaction();

        try {

            /*
             * Prvo zakljucavamo vlasnika organizacije.
             * Isti redoslijed koriste servisi lokacija.
             *
             * Legacy zapisi bez vlasnika i dalje
             * se mogu obrisati prema postojecim pravilima.
             */

            if ($ownerId > 0) {

                $connection
                    ->table('users')
                    ->where('id', $ownerId)
                    ->lockForUpdate()
                    ->first();
            }

            /*
             * Nakon vlasnika zakljucavamo maticni zapis.
             * Dodatno provjeravamo njegovo vlasnistvo.
             */

            $current = $connection
                ->table($this->getTable())
                ->where(
                    $this->getKeyName(),
                    $this->getKey()
                )
                ->lockForUpdate()
                ->first(['user_id']);

            if (! $current) {

                $connection->rollBack(
                    $transactionLevel
                );

                return false;
            }

            if (
                (int) $current->user_id !== $ownerId
            ) {
                throw new RuntimeException(
                    'Resource ownership changed before deletion.'
                );
            }

            /*
             * Pozivamo originalnu Eloquent metodu.
             *
             * SoftDeletes, deleting/deleted dogadaji
             * i ostala postojeca logika ostaju aktivni.
             */

            $deleted = parent::delete();

            /*
             * Ako je brisanje otkazano, ponistavamo
             * i eventualne promjene dodjela.
             */

            if ($deleted !== true) {

                $connection->rollBack(
                    $transactionLevel
                );

                return $deleted;
            }

            $connection->commit();

            return $deleted;

        } catch (Throwable $exception) {

            if (
                $connection->transactionLevel()
                    > $transactionLevel
            ) {
                $connection->rollBack(
                    $transactionLevel
                );
            }

            throw $exception;
        }
    }
}