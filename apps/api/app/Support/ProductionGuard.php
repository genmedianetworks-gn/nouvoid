<?php

namespace App\Support;

use RuntimeException;

/** Produksi menolak jalan dengan setelan yang membocorkan data. */
final class ProductionGuard
{
    public static function check(string $environment, bool $debug, ?string $mailer): void
    {
        if ($environment !== 'production') {
            return;
        }
        if ($debug) {
            throw new RuntimeException('APP_DEBUG harus false di produksi.');
        }
        if (in_array($mailer, ['log', 'array', null], true)) {
            throw new RuntimeException('MAIL_MAILER harus pengirim sungguhan di produksi: kode akun tidak boleh masuk log.');
        }
    }
}
