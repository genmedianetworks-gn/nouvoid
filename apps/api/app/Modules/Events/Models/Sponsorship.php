<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sponsorship extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['committed_amount' => 'integer', 'received_amount' => 'integer', 'surplus_transfer_allowed' => 'boolean', 'approved_at' => 'datetime', 'linked_at' => 'datetime', 'report_notified_at' => 'datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function tier(): BelongsTo
    {
        return $this->belongsTo(SponsorshipTier::class, 'tier_id');
    }

    public function deliverables(): HasMany
    {
        return $this->hasMany(SponsorshipDeliverable::class, 'sponsorship_id')->orderBy('id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(SponsorshipReceipt::class, 'sponsorship_id')->orderBy('id');
    }

    public function agreements(): HasMany
    {
        return $this->hasMany(SponsorshipAgreement::class, 'sponsorship_id')->orderBy('id');
    }
}
