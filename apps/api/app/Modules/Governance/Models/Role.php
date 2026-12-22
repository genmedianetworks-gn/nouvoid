<?php

namespace App\Modules\Governance\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['code', 'name', 'organization_type', 'is_head', 'unit_function'])]
class Role extends Model
{
    protected function casts(): array
    {
        return ['is_head' => 'boolean'];
    }
}
