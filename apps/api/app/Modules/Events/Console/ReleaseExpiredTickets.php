<?php

namespace App\Modules\Events\Console;

use App\Modules\Events\Actions\Tickets;
use Illuminate\Console\Command;

/** Melepas kursi tiket yang lewat batas bayar tanpa bukti. */
class ReleaseExpiredTickets extends Command
{
    protected $signature = 'tickets:release-expired';

    protected $description = 'Lepas tiket yang lewat batas bayar';

    public function handle(Tickets $tickets): int
    {
        $this->info("{$tickets->releaseExpired()} tiket dilepas.");

        return self::SUCCESS;
    }
}
