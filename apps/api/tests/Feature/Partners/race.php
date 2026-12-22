<?php

// Dipakai ConcurrencyTest: satu aksi dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Community\Actions\ListingActions;
use App\Modules\Finance\Actions\VerifyPayment;
use App\Modules\Finance\Models\Payment;
use App\Modules\Partners\Actions\Engagement;
use App\Modules\Partners\Actions\Guarantee;
use App\Modules\Partners\Actions\Placements;
use App\Modules\Partners\Actions\Revoke;
use App\Modules\Partners\Actions\Subscriptions;
use App\Modules\Partners\Actions\Vouchers;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\Voucher;
use App\Support\DomainError;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || ! str_ends_with(config('database.connections.pgsql.database'), '_test')) {
    exit('bukan database uji');
}
[, $action, $userId, $subjectId, $now] = $argv;
Carbon::setTestNow(Carbon::parse($now, 'Asia/Jakarta'));
config(['cache.default' => 'array']);
$user = User::query()->findOrFail($userId);
$partner = fn () => Partner::query()->findOrFail($subjectId);

try {
    match ($action) {
        'approve' => app(Subscriptions::class)->approve($user, $partner()),
        'listing' => app(ListingActions::class)->createForPartner($user, $partner(), [
            'category' => 'sparepart', 'title' => 'Balap '.getmypid(), 'description' => 'x', 'price' => 1000, 'condition' => 'baru', 'location' => 'x',
        ], 'balap-'.getmypid()),
        'pin' => app(Placements::class)->create($user, Partner::query()->where('owner_user_id', $user->id)->sole(), 'pin_thread', ['thread_id' => $subjectId], null),
        'voucher' => app(Vouchers::class)->claim($user, Voucher::query()->findOrFail($subjectId)),
        'click' => app(Engagement::class)->whatsappClick($user, $partner(), 'langsung'),
        'guarantee' => app(Guarantee::class)->claim($user, $partner()),
        'upgrade' => app(Subscriptions::class)->upgrade($user, $partner(), 'premium', 'balap-naik'),
        'revoke' => app(Revoke::class)->handle($user, $partner(), 'Uji.'),
        'verify' => app(VerifyPayment::class)->handle($user, Payment::query()->findOrFail($subjectId)),
    };
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
