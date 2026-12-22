<?php

namespace App\Modules\Community\Console;

use App\Modules\Community\Actions\ListingActions;
use Illuminate\Console\Command;

class ExpireListings extends Command
{
    protected $signature = 'listings:expire';

    protected $description = 'Menutup listing yang lewat masa berlaku';

    public function handle(ListingActions $listings): int
    {
        $this->info($listings->expire().' listing ditutup.');

        return self::SUCCESS;
    }
}
