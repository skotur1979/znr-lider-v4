<?php

namespace App\Models;

class WorkLocationFirstAidKit extends BaseWorkLocationAssignment
{
    protected $table = 'work_location_first_aid_kits';

    protected const SOURCE_MODEL = FirstAidKit::class;
}