<?php

/* Rencana eksekusi query terjadwal, antrean, dan pencarian di nouvoid_perf (isi dulu dengan measure.php seed). */

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

config(['database.connections.pgsql.database' => 'nouvoid_perf']);
DB::purge();

$queries = [
    'tagihan lewat tenggat' => "select id from invoices where status = 'terbit' and due_at < now()",
    'bukti menunggu' => "select id from payments where status = 'menunggu_verifikasi' order by id limit 20",
    'pengeluaran menunggu suara' => "select id from expenses where status = 'diajukan' and voting_deadline_at < now()",
    'event mendatang' => "select id from events where status = 'dibuka' and starts_at > now() order by starts_at limit 20",
    'tahanan tiket lewat batas' => "select id from event_registrations where status = 'menunggu_bayar' and hold_expires_at <= now()",
    'cari listing' => "select id from listings where title ilike '%perf 2999%' or description ilike '%perf 2999%'",
];
foreach ($queries as $name => $sql) {
    $plan = array_column(array_map(fn ($row) => (array) $row, DB::select("explain (analyze, costs off, timing off, buffers off) {$sql}")), 'QUERY PLAN');
    $scan = trim(implode(' | ', array_filter($plan, fn (string $line) => str_contains($line, 'Scan'))));
    preg_match('/Execution Time: ([\d.]+)/', implode("\n", $plan), $time);
    printf("%-28s %8s ms  %s\n", $name, $time[1] ?? '?', preg_replace('/\s+/', ' ', preg_replace('/\(actual[^)]*\)/', '', $scan)));
}
