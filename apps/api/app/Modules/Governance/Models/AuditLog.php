<?php

namespace App\Modules\Governance\Models;

use App\Models\User;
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
            'before' => $before,
            'after' => $subject->attributesToArray(),
        ]);
    }
}
