<?php

namespace App\Modules\Finance\Dues\Console;

use App\Modules\Finance\Dues\Actions\GenerateDues;
use App\Support\BillingGate;
use Illuminate\Console\Command;

class GenerateDuesCommand extends Command
{
    protected $signature = 'dues:generate';

    protected $description = 'Membuat tagihan iuran periode berjalan yang belum ada';

    public function handle(GenerateDues $dues): int
    {
        if ($closed = BillingGate::closedMessage()) {
            $this->info($closed);

            return self::SUCCESS;
        }

        foreach (GenerateDues::TYPES as $type) {
            $result = $dues->handle($type);
            $this->info("{$type} {$result['period']}: {$result['created']} tagihan dibuat.");
            foreach ($result['skipped'] as $skipped) {
                $this->warn("  organisasi {$skipped['organization_id']} dilewati: {$skipped['reason']}");
            }
        }

        return self::SUCCESS;
    }
}
