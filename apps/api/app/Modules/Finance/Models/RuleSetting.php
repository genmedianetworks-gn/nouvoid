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
        return (int) self::current($key);
    }

    public static function string(string $key): string
    {
        return (string) self::current($key);
    }

    /** @return list<string> */
    public static function list(string $key): array
    {
        return (array) self::current($key);
    }

    private static function current(string $key): mixed
    {
        $row = self::query()->where('key', $key)
            ->where('effective_from', '<=', EffectivePermissions::today())
            ->orderByDesc('effective_from')->first();

        return $row ? $row->value : throw new RuntimeException("Aturan {$key} belum diisi.");
    }
}
