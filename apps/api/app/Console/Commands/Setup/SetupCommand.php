<?php

namespace App\Console\Commands\Setup;

use App\Models\User;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Data awal yang belum punya formulir: hanya dari server, atas nama admin sistem aktif
 * (--by), dan tiap perubahan tercatat di audit_logs.
 */
abstract class SetupCommand extends Command
{
    public function handle(): int
    {
        $actor = User::findByEmail((string) $this->option('by'));
        if (! $actor || ! SystemAdmin::isActive($actor)) {
            $this->error('Isi --by dengan email admin sistem yang aktif.');

            return self::FAILURE;
        }

        try {
            $this->info(DB::transaction(fn () => $this->apply($actor)));
        } catch (DomainError $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Menulis perubahan dan mengembalikan satu kalimat hasil. */
    abstract protected function apply(User $actor): string;

    protected function organization(): Organization
    {
        return Organization::query()->find((int) $this->argument('organization'))
            ?? throw new DomainError('not_found', 'Organisasi tidak ditemukan. Lihat daftarnya dengan ops:organizations.');
    }

    protected function required(string $value, string $label, int $max): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $max) {
            throw new DomainError('invalid_value', "{$label} wajib diisi, maksimum {$max} huruf.");
        }

        return $value;
    }
}
