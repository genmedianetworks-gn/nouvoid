<?php

namespace App\Http\Middleware;

use App\Support\DomainError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saringan bot tanpa layanan luar untuk formulir publik: `website` adalah kolom jebakan yang
 * tidak terlihat orang, `form_ms` lama formulir terbuka sebelum dikirim.
 */
class HumanForm
{
    private const MIN_MS = 1500;

    public function handle(Request $request, Closure $next): Response
    {
        $spent = $request->input('form_ms');
        if ($request->filled('website') || ! is_numeric($spent) || (int) $spent < self::MIN_MS) {
            throw new DomainError('bot_suspected', 'Formulir tidak bisa dikirim. Muat ulang halaman lalu coba lagi.');
        }

        return $next($request);
    }
}
