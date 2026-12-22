<?php

namespace App\Modules\Partners\Console;

use App\Modules\Partners\Actions\ResponseMetrics;
use Illuminate\Console\Command;

class ComputeResponseMetrics extends Command
{
    protected $signature = 'partners:response-metrics';

    protected $description = 'Hitung kecepatan balas mitra';

    public function handle(ResponseMetrics $metrics): int
    {
        $metrics->compute();

        return self::SUCCESS;
    }
}
