<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LedgerReversal extends Votable
{
    public function auditPrefix(): string
    {
        return 'reversal';
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(ExpenseApproval::class, 'reversal_id')->orderBy('id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'ledger_entry_id');
    }
}
