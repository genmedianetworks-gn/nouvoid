<?php

namespace App\Modules\Partners\Console;

use App\Modules\Partners\Actions\Ratings;
use Illuminate\Console\Command;

class EvaluateRatings extends Command
{
    protected $signature = 'partners:evaluate-ratings';

    protected $description = 'Usulkan penurunan paket karena rating dan berlakukan yang lewat masa banding';

    public function handle(Ratings $ratings): int
    {
        $this->info("Diusulkan: {$ratings->evaluate()}");

        return self::SUCCESS;
    }
}
