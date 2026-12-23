<?php

namespace App\Modules\Governance\Elections\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['election_id', 'position_id', 'election_voter_id', 'candidate_id'])]
class Vote extends Model
{
    public const UPDATED_AT = null;
}
