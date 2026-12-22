<?php

namespace App\Modules\Content\Console;

use App\Modules\Content\MediaStorage;
use Illuminate\Console\Command;

class PruneMedia extends Command
{
    protected $signature = 'media:prune';

    protected $description = 'Menghapus unggahan foto yang tidak dipakai';

    public function handle(MediaStorage $storage): int
    {
        $this->info($storage->prune().' unggahan dihapus.');

        return self::SUCCESS;
    }
}
