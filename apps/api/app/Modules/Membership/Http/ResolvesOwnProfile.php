<?php

namespace App\Modules\Membership\Http;

use App\Modules\Membership\Models\MemberProfile;
use App\Support\DomainError;
use Illuminate\Http\Request;

trait ResolvesOwnProfile
{
    /** Pemilik selalu diturunkan dari token, tidak pernah dari input client. */
    private function ownProfile(Request $request): MemberProfile
    {
        return $request->user()->memberProfile
            ?? throw new DomainError('member_profile_not_found', 'Akun ini belum menjadi anggota.', 404);
    }
}
