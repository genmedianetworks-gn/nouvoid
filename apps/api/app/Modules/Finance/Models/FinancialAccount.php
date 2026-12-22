<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

class FinancialAccount extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['opening_balance' => 'integer'];
    }
}
