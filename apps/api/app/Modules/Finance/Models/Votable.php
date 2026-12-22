<?php

namespace App\Modules\Finance\Models;

use App\Models\User;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Sesuatu yang disetujui pengurus inti: pengeluaran atau pembalikan. */
abstract class Votable extends Model
{
    protected $guarded = [];

    /** Awalan aksi audit. */
    abstract public function auditPrefix(): string;

    abstract public function approvals(): HasMany;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitter_user_id');
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer', 'requires_unanimous' => 'boolean', 'submitter_is_beneficiary' => 'boolean',
            'voting_deadline_at' => 'datetime', 'decided_at' => 'datetime', 'paid_at' => 'datetime', 'recorded_at' => 'datetime',
        ];
    }
}
