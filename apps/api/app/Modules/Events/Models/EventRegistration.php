<?php

namespace App\Modules\Events\Models;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Membership\Models\MemberProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventRegistration extends Model
{
    protected $guarded = [];

    /** Tidak ikut tersimpan di audit maupun jawaban. */
    protected $hidden = ['phone', 'phone_hash', 'qr_nonce', 'request_fingerprint', 'idempotency_key', 'guest_name', 'phone_last4', 'display_name'];

    protected function casts(): array
    {
        return ['consented_at' => 'datetime', 'checked_in_at' => 'datetime', 'cancelled_at' => 'datetime', 'purged_at' => 'datetime',
            'hold_expires_at' => 'datetime', 'policy_accepted_at' => 'datetime', 'price' => 'integer'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(TicketType::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function memberProfile(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class);
    }
}
