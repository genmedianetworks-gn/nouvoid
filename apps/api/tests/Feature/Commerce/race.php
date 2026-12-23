<?php

// Dipakai ConcurrencyTest: satu aksi dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Commerce\Actions\PlaceOrder;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Organization\Reports\Actions\OrgReports;
use App\Support\DomainError;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || ! str_ends_with(config('database.connections.pgsql.database'), '_test')) {
    exit('bukan database uji');
}
Carbon::setTestNow('2026-12-22 10:00:00 Asia/Jakarta');
config(['cache.default' => 'array']);

[, $action, $userId, $subjectId] = $argv;
$user = User::query()->findOrFail($userId);

try {
    if ($action === 'order') {
        app(PlaceOrder::class)->handle($user, [
            'items' => [['variant_id' => (int) $subjectId, 'quantity' => 1]], 'shipping_rate_id' => (int) $argv[4],
            'recipient_name' => 'Penerima Contoh', 'recipient_phone' => '080000000000', 'address' => 'Jalan Contoh Nomor 1',
        ], "rebut-{$userId}");
    } else {
        app(OrgReports::class)->publish($user, OrgReport::query()->findOrFail($subjectId));
    }
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
