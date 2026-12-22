<?php

namespace App\Modules\Finance\Console;

use App\Modules\Finance\Actions\CloseInvoice;
use Illuminate\Console\Command;

class ExpireInvoices extends Command
{
    protected $signature = 'invoices:expire';

    protected $description = 'Menandai kedaluwarsa tagihan yang lewat tenggat tanpa pembayaran';

    public function handle(CloseInvoice $invoices): int
    {
        $this->info($invoices->expireOverdue().' tagihan kedaluwarsa.');

        return self::SUCCESS;
    }
}
