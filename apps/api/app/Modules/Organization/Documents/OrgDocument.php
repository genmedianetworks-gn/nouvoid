<?php

namespace App\Modules\Organization\Documents;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'organization_id', 'type', 'title', 'version', 'number', 'issued_on', 'valid_until', 'disk', 'path', 'mime',
    'size_bytes', 'sha256', 'visibility', 'status', 'uploaded_by', 'published_by', 'published_at', 'replaces_id',
])]
class OrgDocument extends Model
{
    public const TYPES = ['ad_art', 'akta_legalitas', 'izin_ormas', 'imi', 'sk', 'lainnya'];

    /** Jenis yang hanya punya satu versi berlaku per organisasi. */
    public const SINGLE = ['ad_art', 'akta_legalitas', 'izin_ormas', 'imi'];

    public const VISIBILITIES = ['publik', 'anggota', 'pengurus'];

    protected function casts(): array
    {
        return ['issued_on' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d', 'published_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
