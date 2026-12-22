<?php

namespace App\Modules\Partners\Console;

use App\Modules\Partners\Actions\Applications;
use App\Modules\Partners\Actions\Subscriptions;
use Illuminate\Console\Command;

class EvaluatePartners extends Command
{
    protected $signature = 'partners:evaluate';

    protected $description = 'Akhiri langganan lewat masa, lepas slot, dan hapus KTP yang lewat masa simpan';

    public function handle(Subscriptions $subscriptions, Applications $applications): int
    {
        $subscriptions->evaluate();
        $this->info("KTP dihapus: {$applications->purgeIdentity()}");

        return self::SUCCESS;
    }
}
