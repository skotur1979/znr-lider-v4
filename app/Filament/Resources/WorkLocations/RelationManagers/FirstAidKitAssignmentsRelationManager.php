<?php

namespace App\Filament\Resources\WorkLocations\RelationManagers;

use App\Filament\Resources\FirstAidKits\FirstAidKitResource;
use App\Models\WorkLocationFirstAidKit;
use App\Services\WorkLocationAssignmentService;

class FirstAidKitAssignmentsRelationManager
    extends BaseAssignmentsRelationManager
{
    protected static string $relationship =
        'firstAidKitAssignments';

    protected static ?string $title =
        'Prva pomoć';

    protected const ASSIGNMENT_TYPE =
        WorkLocationAssignmentService::FIRST_AID;

    protected const ASSIGNMENT_MODEL =
        WorkLocationFirstAidKit::class;

    protected const SOURCE_RESOURCE =
        FirstAidKitResource::class;

    protected const SOURCE_RELATION =
        'resource';

    protected const FOREIGN_KEY =
        'resource_id';

    protected const SNAPSHOT_NAME =
        'resource_name';

    protected const ASSIGN_LABEL =
        'Dodijeli ormariće prve pomoći';

    protected const RESOURCE_LABEL =
        'Ormarići prve pomoći';
}
