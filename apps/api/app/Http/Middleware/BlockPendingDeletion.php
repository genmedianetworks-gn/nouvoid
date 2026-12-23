<?php

namespace App\Http\Middleware;

use App\Support\DomainError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Selama menunggu dihapus, akun hanya bisa membaca, keluar, mengganti password, dan membatalkan. */
class BlockPendingDeletion
{
    private const ALLOWED = ['api/v1/me/deletion', 'api/v1/auth/logout', 'api/v1/auth/logout-all', 'api/v1/auth/change-password'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && $request->user()?->deletion_scheduled_for !== null && ! $request->is(...self::ALLOWED)) {
            throw new DomainError('account_pending_deletion', 'Akun ini menunggu dihapus. Batalkan penghapusan dulu untuk melanjutkan.', 409);
        }

        return $next($request);
    }
}
