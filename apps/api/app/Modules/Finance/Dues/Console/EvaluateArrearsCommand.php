<?php

namespace App\Modules\Finance\Dues\Console;

use App\Modules\Finance\Dues\Actions\EvaluateArrears;
use App\Support\BillingGate;
use Illuminate\Console\Command;

class EvaluateArrearsCommand extends Command
{
    protected $signature = 'dues:evaluate';

    protected $description = 'Menerapkan tunggakan dan penangguhan atas iuran yang lewat tenggat';

    public function handle(EvaluateArrears $arrears): int
    {
        if ($closed = BillingGate::closedMessage()) {
            $this->info($closed);

            return self::SUCCESS;
        }

        $this->info($arrears->handle().' iuran ditandai menunggak.');

        return self::SUCCESS;
    }
}
