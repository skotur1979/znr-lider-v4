<?php

namespace App\Filament\Resources\WorkLocations\RelationManagers;

use App\Filament\Resources\DocumentationItems\DocumentationItemResource;
use App\Models\WorkLocationDocumentationItem;
use App\Services\WorkLocationAssignmentService;

class DocumentationAssignmentsRelationManager
    extends BaseAssignmentsRelationManager
{
    protected static string $relationship =
        'documentationAssignments';

    protected static ?string $title =
        'Dokumentacija';

    protected const ASSIGNMENT_TYPE =
        WorkLocationAssignmentService::DOCUMENTATION;

    protected const ASSIGNMENT_MODEL =
        WorkLocationDocumentationItem::class;

    protected const SOURCE_RESOURCE =
        DocumentationItemResource::class;

    protected const SOURCE_RELATION =
        'resource';

    protected const FOREIGN_KEY =
        'resource_id';

    protected const SNAPSHOT_NAME =
        'resource_name';

    protected const ASSIGN_LABEL =
        'Dodijeli dokumentaciju';

    protected const RESOURCE_LABEL =
        'Dokumentacija';
}
