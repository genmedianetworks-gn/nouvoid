<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

class Transfer extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
