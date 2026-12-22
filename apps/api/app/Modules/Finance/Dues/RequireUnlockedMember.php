<?php

namespace App\Modules\Finance\Dues;

use App\Support\DomainError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Menutup fitur anggota yang iurannya menunggak. Tagihan dan unggah bukti tidak memakai ini. */
class RequireUnlockedMember
{
    public function __construct(private readonly Standing $standing) {}

    public function handle(Request $request, Closure $next): Response
    {
        $member = $request->user()->memberProfile;
        if ($member !== null && $this->standing->isLocked($member)) {
            throw new DomainError('membership_suspended', 'Fitur anggota terkunci karena iuran melewati tenggat.', 403);
        }

        return $next($request);
    }
}
