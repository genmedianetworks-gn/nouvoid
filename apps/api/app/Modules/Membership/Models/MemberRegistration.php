<?php

namespace App\Modules\Membership\Models;

use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Membership\Enums\MemberType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hanya ditulis layanan registrasi; client tidak pernah mengisi kolomnya langsung. */
class MemberRegistration extends Model
{
    public const OPEN = ['diajukan', 'menunggu_bayar'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['type' => MemberType::class, 'periods' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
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
