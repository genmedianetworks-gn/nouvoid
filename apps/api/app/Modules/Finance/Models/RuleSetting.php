<?php

namespace App\Modules\Finance\Models;

use App\Modules\Governance\EffectivePermissions;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class RuleSetting extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'json', 'effective_from' => 'date:Y-m-d'];
    }

    /** Nilai yang berlaku hari ini (WIB). */
    public static function int(string $key): int
    {
        $row = self::query()->where('key', $key)
            ->where('effective_from', '<=', EffectivePermissions::today())
            ->orderByDesc('effective_from')->first();

        return $row ? (int) $row->value : throw new RuntimeException("Aturan {$key} belum diisi.");
    }
}
