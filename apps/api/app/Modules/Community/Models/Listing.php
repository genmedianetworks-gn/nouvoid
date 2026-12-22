<?php

namespace App\Modules\Community\Models;

use Illuminate\Database\Eloquent\Builder;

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
        $query->where('status', 'aktif')->where('expires_at', '>', now())->whereNull('hidden_at');
    }
}
