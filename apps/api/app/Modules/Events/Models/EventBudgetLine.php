<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;

class EventBudgetLine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['planned_amount' => 'integer'];
    }
}
