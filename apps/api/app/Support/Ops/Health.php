<?php

namespace App\Support\Ops;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Pemeriksaan per komponen. Hasilnya hanya status, tanpa versi, host, atau pesan error. */
final class Health
{
    private const QUEUE_MAX_AGE_SECONDS = 300;

    private const HEARTBEAT_MAX_AGE_MINUTES = 5;

    /** @return array{healthy: bool, checks: array<string, string>} */
    public function check(): array
    {
        $checks = [
            'database' => $this->probe(fn () => DB::select('select 1')),
            'redis' => $this->probe(fn () => Redis::connection()->ping()),
            'queue' => $this->probe(function () {
                $oldest = method_exists($queue = Queue::connection(), 'creationTimeOfOldestPendingJob')
                    ? $queue->creationTimeOfOldestPendingJob() : null;
                if ($oldest !== null && now()->getTimestamp() - $oldest > self::QUEUE_MAX_AGE_SECONDS) {
                    throw new RuntimeException('Antrean tertahan.');
                }
                if (DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->exists()) {
                    throw new RuntimeException('Ada pekerjaan antrean yang gagal.');
                }
            }),
            'storage' => $this->probe(function () {
                $disk = Storage::disk(config('filesystems.proofs_disk'));
                $path = 'health/'.bin2hex(random_bytes(8));
                if (! $disk->put($path, 'ok') || $disk->get($path) !== 'ok') {
                    throw new RuntimeException('Penyimpanan tidak bisa ditulis.');
                }
                $disk->delete($path);
            }),
        ];
        $healthy = ! in_array('fail', $checks, true);

        // Di PC pengembangan scheduler memang tidak jalan; di server itu kegagalan.
        $checks['scheduler'] = $this->probe(function () {
            $last = DB::table('job_runs')->where('name', ScheduledJobs::HEARTBEAT)->value('last_success_at');
            if ($last === null || now()->parse($last)->lt(now()->subMinutes(self::HEARTBEAT_MAX_AGE_MINUTES))) {
                throw new RuntimeException('Scheduler tidak berdetak.');
            }
        }, report: false);
        if (config('ops.require_scheduler')) {
            $healthy = $healthy && $checks['scheduler'] === 'ok';
        }

        return ['healthy' => $healthy, 'checks' => $checks];
    }

    private function probe(callable $probe, bool $report = true): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable $e) {
            if ($report) {
                report($e);
            }

            return 'fail';
        }
    }
}
