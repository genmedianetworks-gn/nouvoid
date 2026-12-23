<?php

/*
 * Ukur daftar API di database terpisah nouvoid_perf dengan data buatan.
 *   php tests/perf/measure.php seed     (sekali; menghapus dan membuat ulang nouvoid_perf)
 *   php tests/perf/measure.php [keluaran.json]
 * Butuh role database yang boleh CREATE DATABASE. Jangan dijalankan di produksi.
 */

putenv('CACHE_LIMITER=array');
$_ENV['CACHE_LIMITER'] = $_SERVER['CACHE_LIMITER'] = 'array';
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

if (app()->environment('production')) {
    exit("Tidak boleh di produksi.\n");
}
$use = function (string $database): void {
    config(['database.connections.pgsql.database' => $database]);
    DB::purge();
};

if (($argv[1] ?? '') === 'seed') {
    DB::statement('drop database if exists nouvoid_perf with (force)');
    DB::statement('create database nouvoid_perf');
    $use('nouvoid_perf');
    config(['filesystems.proofs_disk' => 'perf', 'filesystems.documents_disk' => 'perf', 'filesystems.media_disk' => 'perf', 'filesystems.default' => 'perf',
        'filesystems.disks.perf' => ['driver' => 'local', 'root' => sys_get_temp_dir().'/nouvoid-perf', 'throw' => true],
        'mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array']);
    Artisan::call('migrate', ['--force' => true]);
    Artisan::call('db:seed', ['--force' => true]);
    $app->detectEnvironment(fn () => 'local');
    Artisan::call('db:seed', ['--class' => 'LocalDemoSeeder', '--force' => true]);

    $chapter = DB::table('organizations')->where('name', 'Chapter Contoh A')->value('id');
    DB::statement("insert into users (name, email, email_verified_at, password, created_at, updated_at)
        select 'Perf '||g, 'perf'||g||'@example.test', now(), 'x', now(), now() from generate_series(1, 3000) g");
    DB::statement("insert into member_profiles (user_id, full_name, member_number, joined_at, type, status, created_at, updated_at, status_source)
        select u.id, u.name, 'PERF-'||u.id, m.joined_at, m.type, m.status, now(), now(), m.status_source
        from users u cross join (select * from member_profiles order by id limit 1) m where u.email like 'perf%'");
    DB::statement("insert into org_members (member_profile_id, organization_id, organization_type, joined_at, status, created_at, updated_at)
        select id, {$chapter}, 'chapter', now() - interval '1 year', (select status from org_members order by id limit 1), now(), now()
        from member_profiles where member_number like 'PERF-%'");
    $category = DB::table('forum_categories')->where('organization_id', $chapter)->value('id') ?? DB::table('forum_categories')->value('id');
    DB::statement("insert into threads (category_id, author_member_id, title, body, last_activity_at, idempotency_key, created_at, updated_at)
        select {$category}, id, 'Thread perf '||id, 'Isi thread buatan untuk ukur performa', now() - (id || ' seconds')::interval, 'perf', now(), now()
        from member_profiles where member_number like 'PERF-%'");
    DB::statement("insert into posts (thread_id, depth, author_member_id, body, idempotency_key, created_at, updated_at)
        select t.id, 1, t.author_member_id, 'Balasan buatan '||g, 'perf-'||t.id||'-'||g, now(), now() from threads t cross join generate_series(1, 3) g");
    DB::statement("insert into listings (seller_member_id, seller_user_id, organization_id, category, title, description, price, condition, location, status, expires_at, idempotency_key, created_at, updated_at)
        select m.id, m.user_id, {$chapter}, l.category, 'Barang perf '||m.id, l.description, l.price, l.condition, l.location, 'aktif', now() + interval '20 days', 'perf', now(), now()
        from member_profiles m cross join (select * from listings order by id limit 1) l where m.member_number like 'PERF-%'");
    DB::statement("insert into events (organization_id, organization_type, type, title, location, starts_at, ends_at, quota, seats_taken, mode, status, created_by, created_at, updated_at)
        select e.organization_id, e.organization_type, e.type, 'Event perf '||g, e.location, now() + (g || ' hours')::interval, now() + ((g + 3) || ' hours')::interval, 500, 5, e.mode, 'dibuka', e.created_by, now(), now()
        from generate_series(1, 800) g cross join (select * from events where organization_id = {$chapter} order by id limit 1) e");
    DB::statement("insert into event_registrations (event_id, guest_name, phone, phone_hash, phone_last4, display_name, status, qr_nonce, consented_at, idempotency_key, request_fingerprint, created_at, updated_at)
        select e.id, 'Tamu '||g, '08'||(1000000000 + e.id * 10 + g), md5(e.id::text||g)||md5(g::text), '0000', 'Tamu '||g, 'terdaftar', substr(md5(g::text), 1, 16), now(), 'perf-'||e.id||'-'||g, md5(g::text)||md5(g::text), now(), now()
        from events e cross join generate_series(1, 5) g where e.title like 'Event perf%'");

    $account = DB::table('financial_accounts')->where('organization_id', $chapter)->whereNull('event_id')->first();
    DB::statement("insert into invoices (number, organization_id, financial_account_id, bank_name, account_number, account_holder, payer_member_profile_id, purpose, reference_type, reference_id, amount, paid_amount, allows_partial, status, due_at, idempotency_key, request_fingerprint, created_at, updated_at)
        select 'PERF-'||m.id, {$chapter}, {$account->id}, 'Bank Contoh', '000', 'Rekening Contoh', m.id, 'registrasi_member', 'member_registrations', 1000000 + m.id, 50000, 0, false, 'terbit', now() + interval '20 days', 'perf-'||m.id, md5(m.id::text)||md5(m.id::text), now(), now()
        from member_profiles m where m.member_number like 'PERF-%'");
    DB::statement("insert into payment_proofs (invoice_id, sha256, disk, path, mime, size, uploaded_by, created_at)
        select i.id, md5(i.id::text)||md5(i.id::text), 'perf', 'x/'||i.id||'.png', 'image/png', 10, m.user_id, now()
        from invoices i join member_profiles m on m.id = i.payer_member_profile_id where i.number like 'PERF-%' and i.id % 2 = 0");
    DB::statement("insert into payments (invoice_id, proof_id, amount, excess_amount, transferred_on, status, submitted_by, created_at, updated_at)
        select p.invoice_id, p.id, 50000, 0, current_date, 'menunggu_verifikasi', p.uploaded_by, now(), now() from payment_proofs p where p.disk = 'perf'");
    DB::statement("insert into expenses (organization_id, financial_account_id, purpose, category, amount, recipient_name, description, submitter_user_id, submitter_is_beneficiary, status, requires_unanimous, min_approvals, threshold_snapshot, voting_deadline_at, idempotency_key, request_fingerprint, created_at, updated_at)
        select e.organization_id, e.financial_account_id, e.purpose, e.category, 1000, 'Vendor', 'Belanja buatan '||g, e.submitter_user_id, false, 'diajukan', false, 3, 3, now() + interval '5 days', 'perf-'||g, e.request_fingerprint, now(), now()
        from generate_series(1, 500) g cross join (select * from expenses order by id limit 1) e");
    DB::statement("insert into expense_approvals (expense_id, board_assignment_id, member_profile_id, user_id, created_at)
        select x.id, b.id, b.member_profile_id, m.user_id, now() from expenses x
        join board_assignments b on b.organization_id = x.organization_id and b.status = 'aktif' join member_profiles m on m.id = b.member_profile_id
        where x.description like 'Belanja buatan%' on conflict do nothing");
    DB::statement('analyze');
    echo "nouvoid_perf siap.\n";
    exit;
}

$use('nouvoid_perf');
config(['cache.default' => 'array']);
$chapter = DB::table('organizations')->where('name', 'Chapter Contoh A')->value('id');
$params = [
    'organization' => $chapter,
    'forumCategory' => DB::table('threads')->value('category_id'),
    'category' => DB::table('threads')->value('category_id'),
    'thread' => DB::table('threads')->max('id'),
    'listing' => DB::table('listings')->max('id'),
    'event' => DB::table('events')->where('title', 'like', 'Event perf%')->min('id'),
];
$personas = ['ketua' => 'anggota@example.test', 'bendahara' => 'bendahara@example.test', 'pusat' => 'privater@example.test'];
$tokens = array_map(fn (string $email) => User::findByEmail($email)->createToken('perf', ['*'], now()->addDay())->plainTextToken, $personas);
$kernel = app(Kernel::class);

$queries = [];
DB::listen(function ($query) use (&$queries) {
    $queries[] = [$query->time, $query->sql, $query->bindings];
});

$call = function (string $path, ?string $token) use ($kernel, &$queries): array {
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    Cache::store('array')->flush();
    $queries = [];
    $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_USER_AGENT' => 'perf-client'] + ($token ? ['HTTP_AUTHORIZATION' => "Bearer {$token}"] : []);
    $request = Request::create($path, 'GET', server: $server);
    $start = hrtime(true);
    $response = $kernel->handle($request);

    return [(hrtime(true) - $start) / 1e6, $response->getStatusCode(), $queries, strlen((string) $response->getContent())];
};

$rows = [];
foreach (Route::getRoutes() as $route) {
    if (! str_starts_with($route->uri(), 'api/') || $route->methods()[0] !== 'GET') {
        continue;
    }
    preg_match_all('/\{(\w+)\??\}/', $route->uri(), $found);
    if (array_diff($found[1], array_keys($params)) !== []) {
        continue;
    }
    $path = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) $params[$m[1]], $route->uri());
    $who = in_array('auth:sanctum', $route->gatherMiddleware(), true) ? $tokens : ['publik' => null];
    foreach ($who as $persona => $token) {
        [, $status, $first, $bytes] = $call($path, $token);
        if ($status !== 200) {
            continue;
        }
        $times = [];
        for ($i = 0; $i < 9; $i++) {
            $times[] = $call($path, $token)[0];
        }
        sort($times);
        usort($first, fn ($a, $b) => $b[0] <=> $a[0]);
        $rows[] = [
            'route' => $route->uri(), 'as' => $persona, 'queries' => count($first), 'p50' => round($times[4]), 'p95' => round($times[8]),
            'db_ms' => round(array_sum(array_column($first, 0))), 'slowest_ms' => round($first[0][0] ?? 0), 'slowest_sql' => $first[0][1] ?? '',
            'kb' => round($bytes / 1024),
        ];
    }
}
usort($rows, fn ($a, $b) => $b['p50'] <=> $a['p50']);
if (isset($argv[1])) {
    file_put_contents($argv[1], json_encode($rows, JSON_PRETTY_PRINT));
}
printf("%-62s %-9s %5s %6s %6s %6s %5s\n", 'rute', 'sebagai', 'query', 'p50', 'p95', 'db', 'KB');
foreach (array_slice($rows, 0, 45) as $r) {
    printf("%-62s %-9s %5d %6d %6d %6d %5d\n", substr($r['route'], 7), $r['as'], $r['queries'], $r['p50'], $r['p95'], $r['db_ms'], $r['kb']);
}
echo count($rows)." pengukuran\n";
