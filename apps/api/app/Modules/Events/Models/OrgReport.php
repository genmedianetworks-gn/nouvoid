<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrgReport extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array', 'published_at' => 'datetime', 'period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d',
            'version' => 'integer', 'income' => 'integer', 'subsidy' => 'integer', 'expense' => 'integer', 'balance' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
