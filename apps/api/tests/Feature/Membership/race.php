<?php

// Dipakai RegistrationConcurrencyTest: satu aksi dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Finance\Actions\VerifyPayment;
use App\Modules\Finance\Models\Payment;
use App\Modules\Membership\Actions\ApplyMember;
use App\Modules\Membership\Actions\ReviewChapter;
use App\Modules\Membership\Actions\ReviewMember;
use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Membership\Models\MemberRegistration;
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
    match ($action) {
        'approve' => app(ReviewMember::class)->approve($user, MemberRegistration::query()->findOrFail($subjectId)),
        'reject' => app(ReviewMember::class)->reject($user, MemberRegistration::query()->findOrFail($subjectId), 'Uji.'),
        'verify' => app(VerifyPayment::class)->handle($user, Payment::query()->findOrFail($subjectId)),
        'endorse' => app(ReviewChapter::class)->approve($user, ChapterRegistration::query()->findOrFail($subjectId)),
        'apply' => app(ApplyMember::class)->handle($user, [
            'type' => 'anggota_chapter', 'chapter_id' => (int) $subjectId, 'full_name' => 'Pendaftar Contoh',
            'city' => 'Kota Contoh', 'adart_version' => '1',
        ], $argv[4]),
    };
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
