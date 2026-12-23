<?php

namespace App\Modules\Commerce\Models;

use Illuminate\Database\Eloquent\Model;

class ShippingRate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['fee' => 'integer', 'is_pickup' => 'boolean', 'is_active' => 'boolean'];
    }
}
