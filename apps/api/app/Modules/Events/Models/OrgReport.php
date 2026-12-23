<?php

namespace App\Modules\Events\Models;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrgReport extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array', 'published_at' => 'datetime', 'period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d',
            'organization_id' => 'integer', 'version' => 'integer', 'income' => 'integer', 'subsidy' => 'integer', 'expense' => 'integer', 'balance' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Null untuk laporan organisasi per periode. */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
