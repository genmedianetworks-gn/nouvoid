<?php

namespace App\Modules\Moderation\Models;

use Illuminate\Database\Eloquent\Model;

class ContentReport extends Model
{
    public const OPEN = ['baru', 'ditinjau'];

    public const REASONS = ['spam', 'kasar', 'penipuan', 'kw_diklaim_original', 'duplikat', 'clickbait', 'tanpa_harga', 'foto_tanpa_izin', 'tidak_pantas', 'lainnya'];

    protected $guarded = [];

    protected $attributes = ['status' => 'baru'];

    protected function casts(): array
    {
        return ['target_snapshot' => 'array', 'handled_at' => 'datetime'];
    }
}
