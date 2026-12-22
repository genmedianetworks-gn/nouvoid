<?php

namespace App\Modules\Moderation\Models;

use Illuminate\Database\Eloquent\Model;

class ContentViolation extends Model
{
    public const CATEGORIES = ['kw_diklaim_original', 'spam', 'duplikat', 'clickbait', 'tanpa_harga', 'foto_tanpa_izin', 'lainnya'];

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
