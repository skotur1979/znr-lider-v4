<?php

namespace App\Models\Concerns;

trait HasTransactionalWorkLocationActivityLink
{
    /*
    |--------------------------------------------------------------------------
    | Transactional work location linking
    |--------------------------------------------------------------------------
    |
    | Kod uspostavljanja nove poveznice provjera lokacije
    | i spremanje matičnog zapisa izvršavaju se unutar
    | iste transakcije baze podataka.
    |
    | Zapisi bez lokacije i redovne izmjene postojećih
    | aktivnosti zadržavaju dosadašnji način spremanja.
    |
    */

    public function save(array $options = [])
    {
        $locationId =
            $this->getAttributes()['work_location_id']
            ?? null;

        $requiresTransaction =
            $locationId !== null
            && (
                ! $this->exists
                || $this->isDirty('work_location_id')
            );

        if (! $requiresTransaction) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(
            function () use ($options): bool {

                return parent::save($options);

            }
        );
    }
}