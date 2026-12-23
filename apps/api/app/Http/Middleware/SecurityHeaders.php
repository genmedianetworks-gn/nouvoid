<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Header keamanan dan id permintaan yang ikut tercatat di setiap baris log. */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $given = (string) $request->headers->get('X-Request-Id');
        $id = preg_match('/^[A-Za-z0-9\-]{8,64}$/', $given) === 1 ? $given : (string) Str::uuid();
        Context::add('request_id', $id);

        $response = $next($request);

        $headers = $response->headers;
        $headers->set('X-Request-Id', $id);
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($request->is('api/*')) {
            $headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
            // Jawaban untuk akun tertentu tidak boleh disimpan cache bersama.
            if ($request->bearerToken() !== null) {
                $headers->set('Cache-Control', 'no-store, private');
            }
        }
        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Versi PHP ditambahkan oleh SAPI, di luar objek response.
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
