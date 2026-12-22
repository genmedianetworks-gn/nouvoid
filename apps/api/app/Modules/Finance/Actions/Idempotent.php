<?php

namespace App\Modules\Finance\Actions;

use App\Support\DomainError;
use Illuminate\Database\Eloquent\Model;

trait Idempotent
{
    /** Kirim ulang dengan kunci sama mengembalikan yang lama; kunci sama dengan isi lain ditolak. */
    private function replay(?Model $existing, string $fingerprint): ?Model
    {
        if ($existing !== null && $existing->request_fingerprint !== $fingerprint) {
            throw new DomainError('idempotency_conflict', 'Kunci ini sudah dipakai untuk kiriman lain.', 409);
        }

        return $existing;
    }

    private function fingerprint(array $data): string
    {
        ksort($data);

        return hash('sha256', json_encode($data));
    }
}
