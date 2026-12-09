<?php

namespace App\Models;

class WorkLocationDocumentationItem extends BaseWorkLocationAssignment
{
    protected $table = 'work_location_documentation_items';

    protected const SOURCE_MODEL = DocumentationItem::class;
}