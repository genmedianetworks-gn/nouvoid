<?php

// Dipakai ConcurrencyTest: satu aksi dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Finance\Actions\PayExpense;
use App\Modules\Finance\Actions\RequestReversal;
use App\Modules\Finance\Actions\SubmitPayment;
use App\Modules\Finance\Actions\VerifyPayment;
use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\LedgerEntry;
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
if (in_array($action, ['resolve', 'vote'], true)) {
    Carbon::setTestNow($argv[4].' Asia/Jakarta');
}
$user = User::query()->findOrFail($userId);

try {
    if ($action === 'verify') {
        app(VerifyPayment::class)->handle($user, Payment::query()->findOrFail($subjectId));
    } elseif ($action === 'pay') {
        app(PayExpense::class)->handle($user, Expense::query()->findOrFail($subjectId), null, null);
    } elseif ($action === 'reverse') {
        app(RequestReversal::class)->handle($user, LedgerEntry::query()->findOrFail($subjectId), 100_000, 'Uji.', $argv[4]);
    } elseif ($action === 'resolve') {
        app(ApprovalVoting::class)->resolve(Expense::query()->findOrFail($subjectId));
    } elseif ($action === 'vote') {
        app(ApprovalVoting::class)->vote($user, Expense::query()->findOrFail($subjectId), 'setuju', null);
    } else {
        app(SubmitPayment::class)->handle($user, Invoice::query()->findOrFail($subjectId),
            new UploadedFile($argv[4], 'bukti.png', null, null, true), ['amount' => 50_000, 'transferred_on' => '2026-12-20']);
    }
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
