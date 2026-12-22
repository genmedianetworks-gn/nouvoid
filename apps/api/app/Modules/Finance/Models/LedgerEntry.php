<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Hanya bertambah. Satu-satunya penulis adalah App\Modules\Finance\Ledger. */
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'amount' => 'integer', 'restricted' => 'boolean'];
    }

    protected static function booted(): void
    {
        $refuse = fn () => throw new LogicException('Buku kas hanya bertambah; koreksi dengan entri pembalik.');
        static::updating($refuse);
        static::deleting($refuse);
    }
}
