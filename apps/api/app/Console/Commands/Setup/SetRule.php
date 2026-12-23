<?php

namespace App\Console\Commands\Setup;

use App\Models\User;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Carbon\CarbonImmutable;

class SetRule extends SetupCommand
{
    protected $signature = 'ops:set-rule {key} {value : Nilai dalam JSON, misalnya 24 atau ["a","b"]}
        {--from= : Tanggal berlaku YYYY-MM-DD, bawaan hari ini} {--by= : Email admin sistem}';

    protected $description = 'Menambah nilai baru untuk aturan yang sudah ada';

    protected function apply(User $actor): string
    {
        $key = (string) $this->argument('key');
        $current = RuleSetting::query()->where('key', $key)->orderByDesc('effective_from')->first()
            ?? throw new DomainError('not_found', 'Aturan itu tidak dikenal. Perintah ini tidak membuat aturan baru.');
        $value = json_decode((string) $this->argument('value'), true);
        if ($value === null || gettype($value) !== gettype($current->value)) {
            throw new DomainError('invalid_value', 'Bentuk nilainya harus sama dengan yang sekarang: '.json_encode($current->value));
        }
        $from = (string) ($this->option('from') ?? EffectivePermissions::today());
        if (! CarbonImmutable::hasFormat($from, 'Y-m-d') || $from < EffectivePermissions::today()) {
            throw new DomainError('invalid_value', 'Tanggal berlaku harus YYYY-MM-DD, hari ini atau sesudahnya.');
        }
        if (RuleSetting::query()->where('key', $key)->where('effective_from', $from)->exists()) {
            throw new DomainError('rule_exists', 'Sudah ada nilai untuk tanggal itu.');
        }

        $rule = RuleSetting::query()->create(['key' => $key, 'value' => $value, 'effective_from' => $from]);
        AuditLog::record($actor, 'rule_setting.created', $rule);

        return "Aturan disimpan, berlaku mulai {$from}.";
    }
}
