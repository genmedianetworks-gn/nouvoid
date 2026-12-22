<?php

namespace App\Modules\Content\Models;

use Illuminate\Database\Eloquent\Model;

class Media extends Model
{
    protected $table = 'media';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['variants' => 'array', 'is_private' => 'boolean'];
    }
}
