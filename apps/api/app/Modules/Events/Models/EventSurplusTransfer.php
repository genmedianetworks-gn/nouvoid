<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;

class EventSurplusTransfer extends Model
{
    protected $guarded = [];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['amount' => 'integer', 'held_amount' => 'integer', 'created_at' => 'datetime'];
    }
}
