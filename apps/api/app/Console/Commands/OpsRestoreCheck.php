<?php

namespace App\Console\Commands;

use App\Support\Ops\Backup;
use Illuminate\Console\Command;
use Throwable;

class OpsRestoreCheck extends Command
{
    protected $signature = 'ops:restore-check {folder? : Folder cadangan; bawaan: yang terbaru}
        {--database=nouvoid_restore : Database sementara untuk uji pulih (dihapus dan dibuat ulang)}
        {--keep : Jangan hapus database hasil pulih}';

    protected $description = 'Pulihkan cadangan ke database terpisah dan cocokkan isinya';

    public function handle(Backup $backup): int
    {
        try {
            $report = $backup->restoreCheck($this->argument('folder'), $this->option('database'), (bool) $this->option('keep'));
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->table(['Pemeriksaan', 'Hasil', 'Keterangan'], $report['rows']);
        $this->line($report['ok'] ? "Uji pulih BERHASIL: {$report['folder']}" : "Uji pulih GAGAL: {$report['folder']}");

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
