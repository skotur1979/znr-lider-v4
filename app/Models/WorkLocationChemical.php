<?php

namespace App\Models;

class WorkLocationChemical extends BaseWorkLocationAssignment
{
    protected $table = 'work_location_chemicals';

    protected const SOURCE_MODEL = Chemical::class;
}