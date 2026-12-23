<?php

namespace App\Console\Commands\Setup;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Organization\Models\Organization;
use Illuminate\Console\Command;

class ListOrganizations extends Command
{
    protected $signature = 'ops:organizations';

    protected $description = 'Daftar organisasi, id, dan jenis kas aktifnya (tanpa nomor rekening)';

    public function handle(): int
    {
        $accounts = FinancialAccount::query()->whereNull('event_id')->where('status', 'aktif')->get()->groupBy('organization_id');
        $this->table(['id', 'tingkat', 'nama', 'status', 'kas'], Organization::query()->orderBy('id')->get()->map(fn (Organization $o) => [
            $o->id, $o->type->value, $o->name, $o->status->value, ($accounts[$o->id] ?? collect())->pluck('type')->join(', ') ?: '-',
        ])->all());

        return self::SUCCESS;
    }
}
