<?php

namespace App\Modules\Identity\Actions;

use App\Models\User;
use App\Modules\Identity\Models\UserIdentity;
use App\Modules\Identity\VerifiedIdentity;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class LinkIdentity
{
    /** $actor wajib akun yang sedang masuk. */
    public function handle(User $actor, VerifiedIdentity $identity): UserIdentity
    {
        return DB::transaction(function () use ($actor, $identity) {
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();

            $existing = UserIdentity::findFor($identity->provider, $identity->providerUserId);

            if ($existing) {
                return $existing->user_id === $actor->id
                    ? $existing
                    : throw new DomainError('identity_already_linked', 'Akun sosial ini sudah tertaut ke akun lain.', 409);
            }

            if ($actor->identities()->where('provider', $identity->provider)->exists()) {
                throw new DomainError('provider_already_linked', 'Akun Anda sudah tertaut ke penyedia ini.', 409);
            }

            return $actor->identities()->create([
                'provider' => $identity->provider,
                'provider_user_id' => $identity->providerUserId,
                'email' => $identity->email,
                'linked_at' => now(),
            ]);
        });
    }
}
