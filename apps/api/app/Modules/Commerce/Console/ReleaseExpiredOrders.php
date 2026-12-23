<?php

namespace App\Modules\Commerce\Console;

use App\Modules\Commerce\Actions\Holds;
use Illuminate\Console\Command;

class ReleaseExpiredOrders extends Command
{
    protected $signature = 'orders:release-expired';

    protected $description = 'Membatalkan pesanan yang lewat batas bayar dan melepas stoknya';

    public function handle(Holds $holds): int
    {
        $this->info($holds->releaseAll().' pesanan dibatalkan.');

        return self::SUCCESS;
    }
}
