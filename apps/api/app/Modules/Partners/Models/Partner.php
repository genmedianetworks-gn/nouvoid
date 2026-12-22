<?php

namespace App\Modules\Partners\Models;

use App\Models\User;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Diisi hanya oleh layanan server; kolom status tidak pernah dari kiriman. */
class Partner extends Model
{
    public const KINDS = ['bengkel', 'toko'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['badge_hold_at' => 'datetime', 'reviewed_at' => 'datetime', 'revoked_at' => 'datetime', 'listings_archived_at' => 'datetime'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function regional(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'regional_id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(PartnerSubscription::class);
    }

    /** Langganan yang berlaku saat ini. Dihitung dari waktu, jadi benar walau scheduler belum jalan. */
    public function current(): ?PartnerSubscription
    {
        return $this->status === 'dicabut' ? null : $this->subscriptions()->current()->with('package')->orderByDesc('id')->first();
    }

    /** Manfaat paket yang berlaku; null bila tidak berlangganan. */
    public function benefit(string $key): mixed
    {
        return $this->current()?->package->benefits[$key] ?? null;
    }

    /** Badge dan prioritas: hanya selama langganan aktif dan tidak ditahan untuk verifikasi ulang. */
    public function badge(): ?array
    {
        $current = $this->badge_hold_at === null ? $this->current() : null;

        return $current ? ['label' => 'Mitra Terverifikasi', 'paid' => true, 'package' => $current->package->name] : null;
    }
}
