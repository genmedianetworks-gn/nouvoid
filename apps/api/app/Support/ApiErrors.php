<?php

namespace App\Support;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Bentuk error tunggal untuk /api: {code, message, errors}. */
final class ApiErrors
{
    public static function render(Throwable $e): ?JsonResponse
    {
        [$status, $code, $message] = match (true) {
            $e instanceof DomainError => [$e->status, $e->errorCode, $e->getMessage()],
            $e instanceof ValidationException => [422, 'validation_failed', 'Data yang dikirim tidak valid.'],
            // Dua permintaan bersamaan atau nama ganda; database yang menolak.
            $e instanceof UniqueConstraintViolationException => [409, 'conflict', 'Data sudah ada atau baru saja diubah.'],
            $e instanceof AuthenticationException => [401, 'unauthenticated', 'Silakan masuk dulu.'],
            $e instanceof HttpExceptionInterface => match ($e->getStatusCode()) {
                403 => [403, 'forbidden', 'Anda tidak berhak melakukan ini.'],
                404 => [404, 'not_found', 'Data tidak ditemukan.'],
                405 => [405, 'method_not_allowed', 'Metode tidak diizinkan.'],
                429 => [429, 'too_many_requests', 'Terlalu banyak permintaan. Coba lagi nanti.'],
                default => [$e->getStatusCode(), 'http_error', 'Permintaan gagal.'],
            },
            // Saat debug biarkan Laravel menampilkan detailnya; selain itu jawaban umum tanpa rincian internal.
            default => config('app.debug') ? [null, null, null] : [500, 'server_error', 'Terjadi kesalahan. Coba lagi nanti.'],
        };

        if ($status === null) {
            return null;
        }

        return response()->json(
            [
                'code' => $code,
                'message' => $message,
                'errors' => $e instanceof ValidationException ? $e->errors() : (object) [],
            ],
            $status,
            $e instanceof HttpExceptionInterface ? $e->getHeaders() : [],
        );
    }
}
