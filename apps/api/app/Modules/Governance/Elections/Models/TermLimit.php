<?php

namespace App\Modules\Governance\Elections\Models;

use App\Modules\Governance\EffectivePermissions;
use Illuminate\Database\Eloquent\Model;

/** Batas periode berturut-turut; berversi menurut tanggal berlaku. */
class TermLimit extends Model
{
    public $timestamps = false;

    public static function max(string $organizationType): int
    {
        return (int) self::query()->where('organization_type', $organizationType)
            ->where('effective_from', '<=', EffectivePermissions::today())
            ->orderByDesc('effective_from')->orderByDesc('id')->valueOrFail('max_consecutive');
    }
}
