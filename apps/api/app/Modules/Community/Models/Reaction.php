<?php

namespace App\Modules\Community\Models;

use Illuminate\Database\Eloquent\Model;

class Reaction extends Model
{
    public const TYPES = ['suka', 'terima_kasih', 'setuju'];

    protected $guarded = [];
}
