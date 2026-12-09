<?php

namespace App\Filament\Resources\WorkLocations\RelationManagers;

use App\Filament\Resources\Chemicals\ChemicalResource;
use App\Models\WorkLocationChemical;
use App\Services\WorkLocationAssignmentService;

class ChemicalAssignmentsRelationManager
    extends BaseAssignmentsRelationManager
{
    protected static string $relationship =
        'chemicalAssignments';

    protected static ?string $title =
        'Kemikalije';

    protected const ASSIGNMENT_TYPE =
        WorkLocationAssignmentService::CHEMICALS;

    protected const ASSIGNMENT_MODEL =
        WorkLocationChemical::class;

    protected const SOURCE_RESOURCE =
        ChemicalResource::class;

    protected const SOURCE_RELATION =
        'resource';

    protected const FOREIGN_KEY =
        'resource_id';

    protected const SNAPSHOT_NAME =
        'resource_name';

    protected const ASSIGN_LABEL =
        'Dodijeli kemikalije';

    protected const RESOURCE_LABEL =
        'Kemikalije';
}