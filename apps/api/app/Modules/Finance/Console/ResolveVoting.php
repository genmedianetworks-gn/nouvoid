<?php

namespace App\Modules\Finance\Console;

use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\LedgerReversal;
use Illuminate\Console\Command;

class ResolveVoting extends Command
{
    protected $signature = 'finance:resolve-voting';

    protected $description = 'Selesaikan voting pengeluaran dan pembalikan yang tenggatnya sudah lewat';

    public function handle(ApprovalVoting $voting): int
    {
        foreach ([Expense::class, LedgerReversal::class] as $model) {
            $model::query()->where('status', 'diajukan')->where('voting_deadline_at', '<=', now())
                ->orderBy('id')->each(fn ($request) => $voting->resolve($request));
        }

        return self::SUCCESS;
    }
}
