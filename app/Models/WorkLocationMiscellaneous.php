<?php

namespace App\Models;

class WorkLocationMiscellaneous extends BaseWorkLocationAssignment
{
    protected $table = 'work_location_miscellaneous';

    protected const SOURCE_MODEL = Miscellaneous::class;
}