<?php

namespace App\Modules\Organization\Enums;

enum OrganizationType: string
{
    case National = 'nasional';
    case Regional = 'regional';
    case Chapter = 'chapter';
}
