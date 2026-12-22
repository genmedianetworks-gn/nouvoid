<?php

namespace App\Modules\Identity\Models;

use App\Models\User;
use App\Modules\Identity\Enums\IdentityProvider;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['provider', 'provider_user_id', 'email', 'linked_at'])]
class UserIdentity extends Model
{
    protected function casts(): array
    {
        return ['provider' => IdentityProvider::class, 'linked_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function findFor(IdentityProvider $provider, string $providerUserId): ?self
    {
        return self::query()->where('provider', $provider)->where('provider_user_id', $providerUserId)->first();
    }
}
