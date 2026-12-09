<?php

namespace App\Filament\Resources\WorkLocations\RelationManagers;

use App\Filament\Resources\Fires\FireResource;
use App\Models\WorkLocationFire;
use App\Services\WorkLocationAssignmentService;

class FireAssignmentsRelationManager
    extends BaseAssignmentsRelationManager
{
    protected static string $relationship =
        'fireAssignments';

    protected static ?string $title =
        'Vatrogasni aparati';

    protected const ASSIGNMENT_TYPE =
        WorkLocationAssignmentService::FIRES;

    protected const ASSIGNMENT_MODEL =
        WorkLocationFire::class;

    protected const SOURCE_RESOURCE =
        FireResource::class;

    protected const SOURCE_RELATION =
        'resource';

    protected const FOREIGN_KEY =
        'resource_id';

    protected const SNAPSHOT_NAME =
        'resource_name';

    protected const ASSIGN_LABEL =
        'Dodijeli vatrogasne aparate';

    protected const RESOURCE_LABEL =
        'Vatrogasni aparati';
}
