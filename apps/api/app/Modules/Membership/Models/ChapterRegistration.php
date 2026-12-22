<?php

namespace App\Modules\Membership\Models;

use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hanya ditulis layanan registrasi; client tidak pernah mengisi kolomnya langsung. */
class ChapterRegistration extends Model
{
    public const OPEN = ['screening', 'moderasi', 'menunggu_bayar'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['term_ends_on' => 'date', 'screened_at' => 'datetime', 'moderated_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function regional(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'regional_id');
    }

    /** Chapter yang terbentuk; kosong sampai disahkan. */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
