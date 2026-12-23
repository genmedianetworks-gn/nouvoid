<?php

namespace App\Console\Commands;

use App\Support\Ops\Backup;
use Illuminate\Console\Command;
use Throwable;

class OpsBackup extends Command
{
    protected $signature = 'ops:backup';

    protected $description = 'Cadangkan database dan berkas privat, terenkripsi, ke BACKUP_DIRECTORY';

    public function handle(Backup $backup): int
    {
        try {
            $folder = $backup->create();
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Cadangan tersimpan: {$folder}");
        $this->info('Cadangan lama dibuang: '.$backup->prune());

        return self::SUCCESS;
    }
}
