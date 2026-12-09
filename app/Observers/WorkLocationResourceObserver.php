<?php

namespace App\Observers;

use App\Services\WorkLocationAssignmentService;
use Illuminate\Database\Eloquent\Model;

class WorkLocationResourceObserver
{
    /*
    |--------------------------------------------------------------------------
    | Brisanje maticnog resursa
    |--------------------------------------------------------------------------
    |
    | Podrzava soft delete i fizicko brisanje.
    | Postojeca logika brisanja maticnih modula
    | ostaje nepromijenjena.
    |
    */

    public function deleting(Model $resource): void
    {
        app(
            WorkLocationAssignmentService::class
        )->closeDeletedResourceAssignments(
            $resource
        );
    }
}