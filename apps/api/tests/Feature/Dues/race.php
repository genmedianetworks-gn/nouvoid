<?php

// Dipakai DuesConcurrencyTest: satu aksi dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Finance\Actions\VerifyPayment;
use App\Modules\Finance\Dues\Actions\EvaluateArrears;
use App\Modules\Finance\Dues\Actions\GenerateDues;
use App\Modules\Finance\Dues\Actions\RenewPrivater;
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
config(['cache.default' => 'array']);

[, $action, $now, $userId, $argument] = $argv;
Carbon::setTestNow(Carbon::parse($now, 'Asia/Jakarta'));
$user = User::query()->find($userId);

try {
    match ($action) {
        'generate' => app(GenerateDues::class)->handle($argument),
        'evaluate' => app(EvaluateArrears::class)->handle(),
        'renew' => app(RenewPrivater::class)->handle($user, 3, $argument),
        'verify' => app(VerifyPayment::class)->handle($user, Payment::query()->findOrFail($argument)),
    };
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
