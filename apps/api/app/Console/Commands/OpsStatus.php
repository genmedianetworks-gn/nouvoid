<?php

namespace App\Console\Commands;

use App\Support\Ops\Health;
use App\Support\Ops\ScheduledJobs;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class OpsStatus extends Command
{
    protected $signature = 'ops:status';

    protected $description = 'Tampilkan pekerjaan yang gagal atau terlambat, antrean gagal, dan kesehatan layanan';

    public function handle(Health $health): int
    {
        $runs = DB::table('job_runs')->get()->keyBy('name');
        $problems = 0;
        $rows = [];
        foreach (ScheduledJobs::all() as $command => [, $maxMinutes]) {
            $run = $runs->get($command);
            $success = $run?->last_success_at ? Carbon::parse($run->last_success_at) : null;
            $failed = $run?->last_failed_at ? Carbon::parse($run->last_failed_at) : null;
            $state = match (true) {
                $failed !== null && ($success === null || $failed->gt($success)) => 'GAGAL',
                $success === null => 'BELUM PERNAH',
                $success->lt(now()->subMinutes($maxMinutes)) => 'TERLAMBAT',
                default => 'ok',
            };
            $problems += $state === 'ok' ? 0 : 1;
            $rows[] = [$command, $state, $success?->setTimezone('Asia/Jakarta')->format('Y-m-d H:i') ?? '-'];
        }
        $this->table(['Pekerjaan', 'Status', 'Terakhir berhasil (WIB)'], $rows);

        $failedJobs = DB::table('failed_jobs')->count();
        $this->line("Antrean gagal: {$failedJobs}".($failedJobs > 0 ? ' (lihat queue:failed, ulangi dengan queue:retry all)' : ''));
        foreach ($health->check()['checks'] as $name => $status) {
            $this->line("Kesehatan {$name}: {$status}");
        }

        return $problems === 0 && $failedJobs === 0 ? self::SUCCESS : self::FAILURE;
    }
}
