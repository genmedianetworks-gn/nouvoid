<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Pengaman rilis: sebelum BILLING_OPENS_ON (tanggal WIB) tidak ada tagihan yang terbit dan
 * pendaftaran anggota ditolak utuh, termasuk yang tarifnya kosong. Kosong = terbuka.
 */
final class BillingGate
{
    /** Pesan penolakan, atau null bila penagihan sudah dibuka. */
    public static function closedMessage(): ?string
    {
        $date = config('ops.billing_opens_on');
        if (blank($date)) {
            return null;
        }
        // Tanggal salah tulis menghentikan tindakan, bukan diam-diam membuka penagihan.
        $opens = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Jakarta');

        return now('Asia/Jakarta')->lt($opens) ? 'Penagihan dibuka tanggal '.$opens->locale('id')->translatedFormat('j F Y').'.' : null;
    }

    public static function assertOpen(): void
    {
        if ($message = self::closedMessage()) {
            throw new DomainError('billing_not_open', $message, 409);
        }
    }
}
