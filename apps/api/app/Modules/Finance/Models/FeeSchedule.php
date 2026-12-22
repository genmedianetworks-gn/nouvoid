<?php

namespace App\Modules\Finance\Models;

use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;

class FeeSchedule extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'integer', 'due_days' => 'integer', 'expires_unpaid' => 'boolean',
            'allows_partial' => 'boolean', 'is_mandatory' => 'boolean', 'effective_from' => 'date:Y-m-d',
        ];
    }

    /** Tarif terbaru organisasi penerima yang sudah berlaku hari ini. */
    public static function current(Organization $organization, InvoicePurpose $purpose, ?Organization $subject = null): ?self
    {
        return self::query()->where('organization_id', $organization->id)->where('purpose', $purpose->value)
            ->where('subject_organization_id', $subject?->id)
            ->where('effective_from', '<=', EffectivePermissions::today())
            ->orderByDesc('effective_from')->first();
    }
}
