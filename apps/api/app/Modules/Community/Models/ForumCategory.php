<?php

namespace App\Modules\Community\Models;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ForumCategory extends Model
{
    /** Makin besar makin terbuka; visibilitas hanya boleh dipersempit. */
    public const OPENNESS = ['chapter' => 0, 'anggota' => 1, 'publik' => 2];

    protected $guarded = [];

    protected $attributes = ['visibility' => 'anggota', 'status' => 'aktif', 'sort_order' => 0];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
