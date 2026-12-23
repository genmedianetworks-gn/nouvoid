<?php

namespace App\Console\Commands;

use App\Support\Ops\ScheduledJobs;
use Illuminate\Console\Command;

/** Dipakai selama belum ada server: menjalankan semua pekerjaan terjadwal satu kali, dengan tangan. */
class OpsRunMaintenance extends Command
{
    protected $signature = 'ops:run-maintenance {--without-backup : Lewati ops:backup}';

    protected $description = 'Jalankan semua pekerjaan terjadwal sekali dan catat hasilnya';

    public function handle(): int
    {
        $failed = 0;
        foreach (array_keys(ScheduledJobs::all()) as $command) {
            if ($command === 'ops:backup' && $this->option('without-backup')) {
                continue;
            }
            $ok = ScheduledJobs::run($command);
            $failed += $ok ? 0 : 1;
            $this->line(($ok ? 'ok    ' : 'GAGAL ').$command);
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
