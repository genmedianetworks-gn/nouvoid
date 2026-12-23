<?php

namespace App\Modules\Events\Models;

use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Event extends Model
{
    public const TYPES = ['kopdar', 'touring', 'bakti_sosial', 'event_nasional', 'lainnya'];

    public const STATUSES = ['draf', 'dibuka', 'berjalan', 'selesai', 'dibatalkan', 'dilaporkan'];

    /** Status yang masih menerima daftar hadir. */
    public const OPEN = ['dibuka', 'berjalan'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'closed_at' => 'datetime', 'quota' => 'integer', 'seats_taken' => 'integer',
            'package_deadline_at' => 'datetime', 'shipping_fee' => 'integer'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function committee(): HasMany
    {
        return $this->hasMany(EventCommittee::class)->whereNull('removed_at')->orderBy('id');
    }

    public function budgetLines(): HasMany
    {
        return $this->hasMany(EventBudgetLine::class)->orderBy('id');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class)->orderBy('id');
    }

    /** Kas khusus event ini; baru ada setelah bendahara membuatnya. */
    public function cash(): HasOne
    {
        return $this->hasOne(FinancialAccount::class);
    }
}
