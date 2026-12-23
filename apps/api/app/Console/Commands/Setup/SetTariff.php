<?php

namespace App\Console\Commands\Setup;

use App\Models\User;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Carbon\CarbonImmutable;

class SetTariff extends SetupCommand
{
    private const PURPOSES = ['registrasi_member', 'registrasi_chapter', 'perpanjangan', 'iuran_tahunan_chapter', 'iuran_bulanan_regional'];

    protected $signature = 'ops:set-tariff {organization : Id organisasi penerima} {purpose} {amount : Rupiah tanpa titik}
        {--period=sekali : sekali, bulan, atau tahun} {--due-days= : Jatuh tempo dalam hari} {--installments : Boleh dicicil}
        {--expires : Hangus bila tidak dibayar} {--from= : Tanggal berlaku YYYY-MM-DD, bawaan hari ini}
        {--subject= : Id organisasi bila tarif khusus satu pembayar} {--by= : Email admin sistem}';

    protected $description = 'Menambah tarif; tarif lama tidak diubah';

    protected function apply(User $actor): string
    {
        $organization = $this->organization();
        $purpose = InvoicePurpose::tryFrom((string) $this->argument('purpose'));
        if ($purpose === null || ! in_array($purpose->value, self::PURPOSES, true)) {
            throw new DomainError('invalid_value', 'Jenis tarif: '.implode(', ', self::PURPOSES).'.');
        }
        if (! in_array($organization->type, $purpose->recipientTypes(), true)) {
            throw new DomainError('invalid_value', 'Tingkat organisasi ini tidak menerima tarif itu.');
        }
        $amount = (string) $this->argument('amount');
        if (! ctype_digit($amount) || (int) $amount < 1) {
            throw new DomainError('invalid_value', 'Nominal harus angka rupiah lebih dari nol, tanpa titik.');
        }
        $period = (string) $this->option('period');
        if (! in_array($period, ['sekali', 'bulan', 'tahun'], true)) {
            throw new DomainError('invalid_value', 'Periode: sekali, bulan, atau tahun.');
        }
        $days = $this->option('due-days');
        if ($days !== null && (! ctype_digit((string) $days) || (int) $days < 1)) {
            throw new DomainError('invalid_value', 'Jatuh tempo harus angka hari.');
        }
        $from = (string) ($this->option('from') ?? EffectivePermissions::today());
        if (! CarbonImmutable::hasFormat($from, 'Y-m-d') || $from < EffectivePermissions::today()) {
            throw new DomainError('invalid_value', 'Tanggal berlaku harus YYYY-MM-DD, hari ini atau sesudahnya.');
        }
        $subject = null;
        if ($this->option('subject') !== null) {
            $subject = Organization::query()->where('parent_id', $organization->id)->find((int) $this->option('subject'))
                ?? throw new DomainError('not_found', 'Organisasi pembayar harus anak organisasi penerima.');
        }
        if (FeeSchedule::query()->where('organization_id', $organization->id)->where('purpose', $purpose->value)
            ->where('subject_organization_id', $subject?->id)->where('effective_from', $from)->exists()) {
            throw new DomainError('tariff_exists', 'Sudah ada tarif untuk tanggal itu.');
        }

        $tariff = FeeSchedule::query()->create([
            'organization_id' => $organization->id, 'subject_organization_id' => $subject?->id, 'purpose' => $purpose->value,
            'amount' => (int) $amount, 'period_unit' => $period, 'due_days' => $days === null ? null : (int) $days,
            'allows_partial' => (bool) $this->option('installments'), 'expires_unpaid' => (bool) $this->option('expires'),
            'effective_from' => $from, 'created_by' => $actor->id,
        ]);
        AuditLog::record($actor, 'fee_schedule.created', $tariff, $organization->id);

        return "Tarif disimpan, berlaku mulai {$from}.";
    }
}
