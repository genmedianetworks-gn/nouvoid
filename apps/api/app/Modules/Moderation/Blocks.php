<?php

namespace App\Modules\Moderation;

use App\Modules\Community\Models\Listing;
use App\Support\DomainError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Blokir menghentikan interaksi dua arah, dan menyembunyikan tulisan yang diblokir dari pemblokir.
 * Antrean moderasi tidak memakai kelas ini.
 */
class Blocks
{
    public function between(int $userId, int $otherId): bool
    {
        return DB::table('user_blocks')->where(fn ($q) => $q->where('blocker_user_id', $userId)->where('blocked_user_id', $otherId))
            ->orWhere(fn ($q) => $q->where('blocker_user_id', $otherId)->where('blocked_user_id', $userId))->exists();
    }

    public function requireInteraction(int $userId, int $otherId): void
    {
        if ($this->between($userId, $otherId)) {
            throw new DomainError('blocked_interaction', 'Tidak bisa berinteraksi dengan pengguna ini.', 403);
        }
    }

    /** @return list<int> */
    public function hiddenFrom(int $userId): array
    {
        return DB::table('user_blocks')->where('blocker_user_id', $userId)->pluck('blocked_user_id')->all();
    }

    /** Menyaring konten milik orang yang diblokir. */
    public function exclude(Builder $query, int $userId): Builder
    {
        $hidden = $this->hiddenFrom($userId);

        if ($hidden === []) {
            return $query;
        }
        // Listing mitra bisa tanpa profil anggota; pemiliknya ada di baris listing.
        if ($query->getModel() instanceof Listing) {
            return $query->whereNotIn('seller_user_id', $hidden);
        }

        return $query->whereDoesntHave('author', fn ($q) => $q->whereIn('user_id', $hidden));
    }
}
