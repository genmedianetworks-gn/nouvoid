<?php

namespace App\Modules\Finance\Models;

use App\Models\User;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Hanya ditulis oleh layanan Finance; client tidak pernah mengisi kolomnya langsung. */
class Invoice extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'purpose' => InvoicePurpose::class, 'status' => InvoiceStatus::class,
            'amount' => 'integer', 'paid_amount' => 'integer', 'allows_partial' => 'boolean',
            'due_at' => 'datetime', 'expires_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function payerOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'payer_organization_id');
    }

    public function payerMember(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, 'payer_member_profile_id');
    }

    public function payerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_user_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    public function outstanding(): int
    {
        return $this->amount - $this->paid_amount;
    }

    /** Dipakai daftar untuk memuat sekali; keputusan tetap membaca database. */
    public function pendingPayments(): HasMany
    {
        return $this->payments()->where('status', PaymentStatus::Pending);
    }

    public function hasPendingPayment(): bool
    {
        if ($this->relationLoaded('pendingPayments')) {
            return $this->getRelation('pendingPayments')->isNotEmpty();
        }

        return $this->payments()->where('status', PaymentStatus::Pending)->exists();
    }

    /** Masih menerima bukti baru. */
    public function isPayable(): bool
    {
        return $this->status->isOpen()
            && ! ($this->status === InvoiceStatus::Issued && $this->expires_at?->isPast());
    }
}
