<?php

namespace App\Filament\Resources\WorkLocations\RelationManagers;

use App\Filament\Resources\Machines\MachineResource;
use App\Models\WorkLocationMachine;
use App\Services\WorkLocationAssignmentService;

class MachineAssignmentsRelationManager
    extends BaseAssignmentsRelationManager
{
    protected static string $relationship =
        'machineAssignments';

    protected static ?string $title =
        'Radna oprema';

    protected const ASSIGNMENT_TYPE =
        WorkLocationAssignmentService::MACHINES;

    protected const ASSIGNMENT_MODEL =
        WorkLocationMachine::class;

    protected const SOURCE_RESOURCE =
        MachineResource::class;

    protected const SOURCE_RELATION =
        'machine';

    protected const FOREIGN_KEY =
        'machine_id';

    protected const SNAPSHOT_NAME =
        'machine_name';

    protected const ASSIGN_LABEL =
        'Dodijeli radnu opremu';

    protected const RESOURCE_LABEL =
        'Radna oprema';
}
