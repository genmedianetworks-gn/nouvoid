<?php

namespace App\Modules\Partners\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerDocument extends Model
{
    public const KIND = 'dokumen';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['queued_at' => 'datetime', 'released_at' => 'datetime', 'purged_at' => 'datetime'];
    }
}
