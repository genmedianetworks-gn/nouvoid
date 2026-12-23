<?php

namespace App\Modules\Governance\Elections\Models;

use App\Modules\Governance\Models\Position;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['election_id', 'organization_id', 'position_id', 'is_head', 'method', 'state', 'winner_candidate_id', 'consensus_note'])]
class ElectionPosition extends Model
{
    public $timestamps = false;

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }
}
