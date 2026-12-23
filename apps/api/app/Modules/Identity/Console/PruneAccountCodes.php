<?php

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Actions\AccountCodes;
use Illuminate\Console\Command;

class PruneAccountCodes extends Command
{
    protected $signature = 'accounts:prune-codes';

    protected $description = 'Menghapus data pendaftaran dan lupa password yang tidak diselesaikan';

    public function handle(AccountCodes $codes): int
    {
        $this->info($codes->prune().' data dihapus.');

        return self::SUCCESS;
    }
}
