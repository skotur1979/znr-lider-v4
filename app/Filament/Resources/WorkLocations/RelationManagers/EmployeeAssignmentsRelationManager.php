<?php

namespace App\Filament\Resources\WorkLocations\RelationManagers;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Models\WorkLocationEmployee;
use App\Services\WorkLocationAssignmentService;

class EmployeeAssignmentsRelationManager
    extends BaseAssignmentsRelationManager
{
    protected static string $relationship =
        'employeeAssignments';

    protected static ?string $title =
        'Zaposlenici';

    protected const ASSIGNMENT_TYPE =
        WorkLocationAssignmentService::EMPLOYEES;

    protected const ASSIGNMENT_MODEL =
        WorkLocationEmployee::class;

    protected const SOURCE_RESOURCE =
        EmployeeResource::class;

    protected const SOURCE_RELATION =
        'employee';

    protected const FOREIGN_KEY =
        'employee_id';

    protected const SNAPSHOT_NAME =
        'employee_name';

    protected const ASSIGN_LABEL =
        'Dodijeli zaposlenike';

    protected const RESOURCE_LABEL =
        'Zaposlenici';
}
