<?php

namespace App\Modules\Partners\Models;

use App\Modules\Finance\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartnerSubscription extends Model
{
    public const OPEN = ['pemeriksaan_berkas', 'antre_slot', 'menunggu_bayar'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['price_snapshot' => 'integer', 'amount_due' => 'integer', 'activated_at' => 'datetime', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function scopeCurrent(Builder $query): void
    {
        $query->where('status', 'aktif')->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(PartnerPackage::class, 'package_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function effectiveStatus(): string
    {
        return $this->status === 'aktif' && $this->ends_at->lessThanOrEqualTo(now()) ? 'kedaluwarsa' : $this->status;
    }
}
