<?php

namespace App\Modules\Governance\Elections\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['organization_id', 'election_id', 'from_name', 'to_name', 'type', 'handed_on', 'minutes', 'recorded_by'])]
class Handover extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['handed_on' => 'date:Y-m-d'];
    }
}
