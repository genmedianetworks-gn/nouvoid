<?php

namespace App\Modules\Identity\Console;

use App\Modules\Identity\Actions\AccountDeletion;
use Illuminate\Console\Command;

class DeleteDueAccounts extends Command
{
    protected $signature = 'accounts:delete-due';

    protected $description = 'Menghapus (menganonimkan) akun yang masa tunggunya sudah lewat';

    public function handle(AccountDeletion $deletion): int
    {
        $this->info($deletion->runDue().' akun dihapus.');

        return self::SUCCESS;
    }
}
