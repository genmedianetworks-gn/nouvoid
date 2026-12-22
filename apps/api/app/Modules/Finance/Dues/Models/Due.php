<?php

namespace App\Modules\Finance\Dues\Models;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Iuran organisasi. Hanya ditulis layanan iuran. */
abstract class Due extends Model
{
    public const OPEN = ['belum_bayar', 'menunggak'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'due_at' => 'datetime', 'paid_at' => 'datetime', 'waived_at' => 'datetime'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    abstract public function periodLabel(): string;
}
