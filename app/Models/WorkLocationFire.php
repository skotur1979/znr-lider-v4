<?php

namespace App\Models;

class WorkLocationFire extends BaseWorkLocationAssignment
{
    protected $table = 'work_location_fires';

    protected const SOURCE_MODEL = Fire::class;
}