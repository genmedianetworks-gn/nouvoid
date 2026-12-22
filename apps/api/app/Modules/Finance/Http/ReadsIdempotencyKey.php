<?php

namespace App\Modules\Finance\Http;

use App\Support\DomainError;
use Illuminate\Http\Request;

trait ReadsIdempotencyKey
{
    protected function idempotencyKey(Request $request): string
    {
        $key = (string) $request->header('Idempotency-Key');
        if ($key === '' || strlen($key) > 100) {
            throw new DomainError('idempotency_key_required', 'Header Idempotency-Key wajib diisi (maksimum 100 karakter).');
        }

        return $key;
    }
}
