<?php

return [
    // DSN proyek Sentry; kosong = pemantauan error tidak aktif.
    'sentry_dsn' => env('SENTRY_DSN'),

    // Tanggal WIB (YYYY-MM-DD) tagihan pertama boleh terbit; kosong = sudah terbuka.
    'billing_opens_on' => env('BILLING_OPENS_ON'),

    // Alamat dasar akun contoh di staging (nama+peran@domain).
    'staging_tester_email' => env('STAGING_TESTER_EMAIL'),

    // true di server: health check gagal bila scheduler tidak berdetak.
    'require_scheduler' => (bool) env('HEALTH_REQUIRE_SCHEDULER', env('APP_ENV') === 'production'),

    'backup' => [
        // Folder di disk lain (mis. disk eksternal). Wajib diisi untuk ops:backup.
        'directory' => env('BACKUP_DIRECTORY'),
        // Kunci enkripsi, buat dengan: php -r "echo bin2hex(random_bytes(32));". Simpan terpisah dari cadangan.
        'key' => env('BACKUP_KEY'),
        'pg_bin' => env('BACKUP_PG_BIN'),
        'keep' => ['daily' => 7, 'weekly' => 4, 'monthly' => 6],
    ],

    'retention' => [
        'order_address_days' => 90,
        'partner_event_months' => 13,
    ],
];
