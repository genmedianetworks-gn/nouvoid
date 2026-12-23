<?php

namespace App\Modules\Community\Models;

use App\Models\User;
use App\Modules\Partners\Models\Partner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Listing extends Content
{
    public const KIND = 'listing';

    public const CATEGORIES = ['motor', 'sparepart', 'aksesori'];

    public const CONDITIONS = ['baru', 'bekas'];

    protected function casts(): array
    {
        return [
            'price' => 'integer', 'expires_at' => 'datetime', 'sold_at' => 'datetime',
            'closed_at' => 'datetime', 'hidden_at' => 'datetime',
        ];
    }

    public function authorColumn(): string
    {
        return 'seller_member_id';
    }

    /** Listing mitra bisa dimiliki akun usaha tanpa profil anggota. */
    public function authorUserId(): int
    {
        return $this->seller_user_id;
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function organizationId(): int
    {
        return $this->organization_id;
    }

    /** Lewat masa berlaku dianggap tutup walau scheduler belum berjalan. */
    public function effectiveStatus(): string
    {
        return $this->status === 'aktif' && $this->expires_at->lessThanOrEqualTo(now()) ? 'ditutup' : $this->status;
    }

    public function closedReason(): ?string
    {
        return $this->status === 'aktif' && $this->effectiveStatus() === 'ditutup' ? 'kedaluwarsa' : $this->closed_reason;
    }

    public function scopeOnSale(Builder $query): void
    {
        $query->where('status', 'aktif')->where('expires_at', '>', now())->whereNull('hidden_at')
            // Disembunyikan selama penjualnya menunggu penghapusan akun.
            ->whereNotIn('seller_user_id', User::query()->select('id')->whereNotNull('deletion_scheduled_for'));
    }
}
