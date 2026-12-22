<?php

// Dipakai ConcurrencyTest: satu aksi dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Finance\Actions\SubmitPayment;
use App\Modules\Finance\Actions\VerifyPayment;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Support\DomainError;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || ! str_ends_with(config('database.connections.pgsql.database'), '_test')) {
    exit('bukan database uji');
}
Carbon::setTestNow('2026-12-22 10:00:00 Asia/Jakarta');
config(['filesystems.disks.local.root' => getenv('FINANCE_PROOF_ROOT'), 'cache.default' => 'array']);

[, $action, $userId, $subjectId] = $argv;
$user = User::query()->findOrFail($userId);

try {
    if ($action === 'verify') {
        app(VerifyPayment::class)->handle($user, Payment::query()->findOrFail($subjectId));
    } else {
        app(SubmitPayment::class)->handle($user, Invoice::query()->findOrFail($subjectId),
            new UploadedFile($argv[4], 'bukti.png', null, null, true), ['amount' => 50_000, 'transferred_on' => '2026-12-20']);
    }
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
