<?php

// Dipakai ConcurrencyTest: satu aksi dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Commerce\Actions\PlaceOrder;
use App\Modules\Events\Actions\Attendance;
use App\Modules\Events\Actions\EventLifecycle;
use App\Modules\Events\Actions\PrizeDraws;
use App\Modules\Events\Actions\Reports;
use App\Modules\Events\Actions\Sponsorships;
use App\Modules\Events\Actions\SurplusTransfers;
use App\Modules\Events\Actions\Tickets;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPrize;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Finance\Actions\VerifyPayment;
use App\Modules\Finance\Models\Payment;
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
    if ($action === 'rsvp') {
        app(Attendance::class)->registerGuest(Event::query()->findOrFail($subjectId), 'Peserta', $argv[4], 'r-'.getmypid());
    } elseif ($action === 'checkin') {
        [, $already] = app(Attendance::class)->checkIn($user, Event::query()->findOrFail($subjectId), null, (int) $argv[4]);
        echo $already ? 'already' : 'ok';
        exit;
    } elseif ($action === 'cancel') {
        app(EventLifecycle::class)->move($user, Event::query()->findOrFail($subjectId), 'dibatalkan', 'Uji.');
    } elseif ($action === 'buy') {
        app(Tickets::class)->buy($user, Event::query()->findOrFail($subjectId), (int) $argv[4], 'Peserta', 'b-'.getmypid());
    } elseif ($action === 'package') {
        app(Tickets::class)->buy($user, Event::query()->findOrFail($subjectId), (int) $argv[4], 'Peserta', 'p-'.getmypid(),
            ['goods' => [['bundle_item_id' => (int) $argv[5], 'variant_id' => (int) $argv[6]]]]);
    } elseif ($action === 'order') {
        app(PlaceOrder::class)->handle($user, ['items' => [['variant_id' => (int) $subjectId, 'quantity' => 1]],
            'shipping_rate_id' => (int) $argv[4], 'recipient_name' => 'Penerima Contoh', 'recipient_phone' => '080000000000',
            'address' => 'Jalan Contoh 1'], 'o-'.getmypid());
    } elseif ($action === 'draw') {
        app(PrizeDraws::class)->draw($user, EventPrize::query()->findOrFail($subjectId), null, null, 'd-'.getmypid());
    } elseif ($action === 'agree') {
        app(Sponsorships::class)->agree($user, Sponsorship::query()->findOrFail($subjectId));
    } elseif ($action === 'verify') {
        app(VerifyPayment::class)->handle($user, Payment::query()->findOrFail($subjectId));
    } elseif ($action === 'surplus') {
        app(SurplusTransfers::class)->handle($user, Event::query()->findOrFail($subjectId), 's-'.getmypid());
    } else {
        app(Reports::class)->publish($user, OrgReport::query()->findOrFail($subjectId));
    }
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
