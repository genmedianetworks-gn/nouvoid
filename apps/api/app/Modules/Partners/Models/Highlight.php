<?php

namespace App\Modules\Partners\Models;

use Illuminate\Database\Eloquent\Model;

class Highlight extends Model
{
    public const KIND = 'highlight';

    protected $table = 'partner_highlights';

    protected $guarded = [];
}
