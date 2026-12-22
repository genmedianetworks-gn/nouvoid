<?php

namespace App\Modules\Identity\Actions;

use App\Models\User;
use App\Modules\Identity\Models\UserIdentity;
use App\Modules\Identity\VerifiedIdentity;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Login sosial hanya membuat atau membuka akun users, tidak pernah membuat member. */
class ResolveSocialLogin
{
    public function __construct(private LinkIdentity $link) {}

    public function handle(VerifiedIdentity $identity): User
    {
        $existing = UserIdentity::findFor($identity->provider, $identity->providerUserId);

        if ($existing) {
            return $existing->user;
        }

        if ($identity->email === null) {
            throw new DomainError('email_required', 'Penyedia tidak mengirim email.');
        }

        // Email sama tidak pernah digabung otomatis.
        if (User::findByEmail($identity->email)) {
            throw new DomainError('account_link_required', 'Masuk ke akun Anda dulu, lalu tautkan akun sosial.', 409);
        }

        return DB::transaction(function () use ($identity) {
            $user = new User(['name' => $identity->name ?? 'Pengguna', 'email' => $identity->email]);
            $user->email_verified_at = $identity->emailVerified ? now() : null;
            $user->save();

            $this->link->handle($user, $identity);

            return $user;
        });
    }
}
