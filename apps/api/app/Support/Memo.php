<?php

namespace App\Support;

use Closure;

/**
 * Ingatan sebentar untuk hasil baca yang dipakai berulang dalam satu permintaan (terutama izin).
 * Dikosongkan oleh setiap query tulis dan setiap rollback, jadi keputusan izin tidak pernah
 * memakai data sebelum perubahan. Lihat AppServiceProvider.
 */
final class Memo
{
    /** @var array<string, mixed> */
    private array $items = [];

    public function get(string $key, Closure $make): mixed
    {
        // Detik ikut kunci: masa jabatan yang habis terbaca tanpa menunggu ada query tulis.
        $key .= ':'.now()->getTimestamp();
        if (! array_key_exists($key, $this->items)) {
            $this->items[$key] = $make();
        }

        return $this->items[$key];
    }

    public function flush(): void
    {
        $this->items = [];
    }
}
