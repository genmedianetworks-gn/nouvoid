<?php

// Dipakai ConcurrencyTest: satu aksi dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Community\Actions\ForumActions;
use App\Modules\Community\Actions\ListingActions;
use App\Modules\Community\Models\Listing;
use App\Modules\Community\Models\Thread;
use App\Modules\Moderation\Actions\Moderate;
use App\Modules\Moderation\Models\ContentReport;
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
        'sold' => app(ListingActions::class)->sold($user, Listing::query()->findOrFail($subjectId)),
        'reply' => app(ForumActions::class)->createPost($user, Thread::query()->findOrFail($subjectId), ['body' => 'Balapan.'], 'balap'),
        'react' => app(ForumActions::class)->react($user, Thread::query()->findOrFail($subjectId), 'suka'),
        'resolve' => app(Moderate::class)->resolve($user, ContentReport::query()->findOrFail($subjectId), 'sembunyikan', 'Uji.', null),
    };
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
