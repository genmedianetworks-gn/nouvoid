<?php

namespace App\Modules\Partners\Models;

use App\Modules\Governance\EffectivePermissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class PartnerPackage extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['price' => 'integer', 'rank' => 'integer', 'duration_months' => 'integer', 'benefits' => 'array', 'effective_from' => 'date:Y-m-d'];
    }

    /** Versi terbaru tiap kode yang sudah berlaku dan masih dijual, urut tingkat. */
    public static function onSale(): Collection
    {
        return self::query()->where('effective_from', '<=', EffectivePermissions::today())->where('status', '!=', 'draf')
            ->orderByDesc('effective_from')->orderByDesc('id')->get()->unique('code')
            ->where('status', 'aktif')->sortBy('rank')->values();
    }
}
