<?php

namespace App\Modules\Governance\Models;

use App\Models\User;
use App\Modules\Events\Names;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['actor_user_id', 'action', 'subject_type', 'subject_id', 'organization_id', 'before', 'after'])]
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }

    /** Panggil di dalam transaksi yang sama dengan perubahannya. */
    public static function record(?User $actor, string $action, Model $subject, ?int $organizationId = null, ?array $before = null): void
    {
        self::query()->create([
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'subject_type' => $subject->getTable(),
            'subject_id' => $subject->getKey(),
            'organization_id' => $organizationId,
            'before' => $before === null ? null : self::masked($before),
            'after' => self::masked($subject->attributesToArray()),
        ]);
    }

    /**
     * Tabel ini hanya bertambah, jadi nomor rekening dan data kontak disamarkan sebelum disimpan.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function masked(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = match (true) {
                is_array($value) => self::masked($value),
                ! is_string($value) || $value === '' => $value,
                $key === 'account_number' => '****'.mb_substr($value, -4),
                $key === 'sponsor_email' => mb_substr($value, 0, 1).'***'.strstr($value, '@'),
                $key === 'donor_name' => Names::mask($value),
                default => $value,
            };
        }

        return $data;
    }
}
