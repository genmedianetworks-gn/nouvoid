<?php

// Dipakai ConcurrencyTest: satu aksi pemilihan dalam proses PHP tersendiri. Hanya untuk database uji.

use App\Models\User;
use App\Modules\Governance\Elections\Actions\Ballots;
use App\Modules\Governance\Elections\Actions\Ratification;
use App\Modules\Governance\Elections\Models\Election;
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

[, $now, $action, $userId, $electionId] = $argv;
Carbon::setTestNow($now);
$user = User::query()->findOrFail($userId);
$election = Election::query()->findOrFail($electionId);

try {
    match ($action) {
        'vote' => app(Ballots::class)->cast($user, $election, (int) $argv[5], (int) $argv[6]),
        'open' => app(Ballots::class)->open($user, $election),
        'close' => app(Ballots::class)->close($user, $election),
        'ratify' => app(Ratification::class)->ratify($user, $election),
    };
    echo 'ok';
} catch (DomainError $e) {
    echo $e->errorCode;
}
