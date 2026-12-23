<?php

namespace App\Console\Commands\Setup;

use App\Models\User;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;

class SetAccount extends SetupCommand
{
    private const TYPES = ['umum', 'merchandise', 'internal_chapter'];

    protected $signature = 'ops:set-account {organization : Id organisasi} {type : umum, merchandise, atau internal_chapter}
        {--update : Ganti bank, nomor, dan atas nama kas yang sudah ada} {--by= : Email admin sistem}';

    protected $description = 'Membuat kas atau memperbarui rekening tujuannya; data rekening ditanyakan, bukan lewat argumen';

    protected function apply(User $actor): string
    {
        $organization = $this->organization();
        $type = (string) $this->argument('type');
        if (! in_array($type, self::TYPES, true)) {
            throw new DomainError('invalid_value', 'Jenis kas: '.implode(', ', self::TYPES).'.');
        }
        if ($type === 'internal_chapter' && $organization->type->value !== 'chapter') {
            throw new DomainError('invalid_value', 'Kas internal hanya untuk chapter.');
        }

        $account = FinancialAccount::query()->where('organization_id', $organization->id)->where('type', $type)
            ->where('status', 'aktif')->lockForUpdate()->first();
        if ($account !== null && ! $this->option('update')) {
            throw new DomainError('account_exists', 'Kas itu sudah ada. Pakai --update untuk mengganti rekeningnya.');
        }
        if ($account === null && $this->option('update')) {
            throw new DomainError('not_found', 'Kas itu belum ada.');
        }

        // Ditanyakan supaya nomor rekening tidak tersimpan di riwayat shell.
        $bank = [
            'bank_name' => $this->required((string) $this->ask('Nama bank'), 'Nama bank', 100),
            'account_number' => $this->required((string) $this->ask('Nomor rekening'), 'Nomor rekening', 40),
            'account_holder' => $this->required((string) $this->ask('Atas nama'), 'Atas nama', 150),
        ];

        if ($account !== null) {
            $before = $account->attributesToArray();
            $account->update($bank);
            AuditLog::record($actor, 'account.updated', $account, $organization->id, $before);

            return 'Rekening diperbarui. Tagihan yang sudah terbit tetap menunjuk rekening lama.';
        }

        $opening = trim((string) $this->ask('Saldo awal dalam rupiah (terkunci setelah disimpan)', '0'));
        if (! ctype_digit($opening)) {
            throw new DomainError('invalid_value', 'Saldo awal harus angka rupiah tanpa titik.');
        }
        $account = FinancialAccount::query()->create($bank + [
            'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
            'name' => $type === 'umum' ? 'Kas umum' : ($type === 'merchandise' ? 'Kas merchandise' : 'Kas internal'),
            'type' => $type, 'opening_balance' => (int) $opening,
        ]);
        AuditLog::record($actor, 'account.created', $account, $organization->id);

        return 'Kas dibuat.';
    }
}
