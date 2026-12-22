<?php

namespace App\Modules\Partners\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuaranteeClaim extends Model
{
    protected $table = 'partner_guarantee_claims';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['formula' => 'array', 'valid_clicks' => 'integer', 'used_value' => 'integer', 'refund_amount' => 'integer', 'transferred_on' => 'date:Y-m-d'];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }
}
