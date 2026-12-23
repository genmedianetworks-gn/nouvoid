<?php

namespace App\Support\Ops;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Throwable;

/** Satu daftar pekerjaan terjadwal: dipakai scheduler, ops:run-maintenance, dan ops:status. */
final class ScheduledJobs
{
    public const HEARTBEAT = 'scheduler';

    /** @return array<string, array{0: string, 1: int}> perintah => [jadwal cron, jeda wajar maksimum dalam menit] */
    public static function all(): array
    {
        return [
            'orders:release-expired' => ['* * * * *', 10],
            'tickets:release-expired' => ['* * * * *', 10],
            'finance:resolve-voting' => ['* * * * *', 10],
            'partners:evaluate' => ['0 * * * *', 120],
            'listings:expire' => ['10 0 * * *', 1560],
            'invoices:expire' => ['15 0 * * *', 1560],
            'dues:generate' => ['20 0 * * *', 1560],
            'dues:evaluate' => ['30 0 * * *', 1560],
            'partners:response-metrics' => ['40 0 * * *', 1560],
            'media:prune' => ['0 1 * * *', 1560],
            'events:purge-guest-data' => ['20 1 * * *', 1560],
            'accounts:prune-codes' => ['30 1 * * *', 1560],
            'partners:evaluate-ratings' => ['40 1 * * *', 1560],
            'sanctum:prune-expired --hours=24' => ['50 1 * * *', 1560],
            'ops:prune-personal-data' => ['0 2 * * *', 1560],
            // Sesudah cadangan malam, supaya keadaan sebelum penghapusan masih ada.
            'accounts:delete-due' => ['15 3 * * *', 1560],
            'ops:backup' => ['30 2 * * *', 1440],
        ];
    }

    public static function register(): void
    {
        foreach (self::all() as $command => [$cron]) {
            /** @var Event $event */
            $event = Schedule::command($command)->cron($cron)->timezone('Asia/Jakarta')->withoutOverlapping();
            $event->before(fn () => self::mark($command, 'last_started_at'))
                ->onSuccess(fn () => self::mark($command, 'last_success_at'))
                ->onFailure(fn () => self::mark($command, 'last_failed_at'));
        }
        Schedule::call(fn () => self::mark(self::HEARTBEAT, 'last_success_at'))->everyMinute()->name(self::HEARTBEAT);
    }

    /** Menjalankan satu pekerjaan sekarang dan mencatat hasilnya. Aman diulang. */
    public static function run(string $command): bool
    {
        self::mark($command, 'last_started_at');
        try {
            $ok = Artisan::call($command) === 0;
        } catch (Throwable $e) {
            report($e);
            $ok = false;
        }
        self::mark($command, $ok ? 'last_success_at' : 'last_failed_at');

        return $ok;
    }

    public static function mark(string $name, string $column): void
    {
        DB::table('job_runs')->upsert([['name' => $name, $column => now()]], ['name'], [$column]);
    }
}
