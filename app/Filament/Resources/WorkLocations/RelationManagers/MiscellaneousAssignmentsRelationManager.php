<?php

namespace App\Filament\Resources\WorkLocations\RelationManagers;

use App\Filament\Resources\Miscellaneouses\MiscellaneousResource;
use App\Models\WorkLocationMiscellaneous;
use App\Services\WorkLocationAssignmentService;

class MiscellaneousAssignmentsRelationManager
    extends BaseAssignmentsRelationManager
{
    protected static string $relationship =
        'miscellaneousAssignments';

    protected static ?string $title =
        'Ostala ispitivanja';

    protected const ASSIGNMENT_TYPE =
        WorkLocationAssignmentService::MISCELLANEOUS;

    protected const ASSIGNMENT_MODEL =
        WorkLocationMiscellaneous::class;

    protected const SOURCE_RESOURCE =
        MiscellaneousResource::class;

    protected const SOURCE_RELATION =
        'resource';

    protected const FOREIGN_KEY =
        'resource_id';

    protected const SNAPSHOT_NAME =
        'resource_name';

    protected const ASSIGN_LABEL =
        'Dodijeli ispitivanja';

    protected const RESOURCE_LABEL =
        'Ostala ispitivanja';
}
