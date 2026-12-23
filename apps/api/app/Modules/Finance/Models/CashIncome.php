<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Pemasukan manual kas event: donasi dan sejenisnya. Bukan sponsor, tiket, atau tagihan. */
class CashIncome extends Model
{
    public const UPDATED_AT = null;

    public const CATEGORIES = ['donasi', 'pemasukan_lain'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'received_on' => 'date:Y-m-d'];
    }
}
