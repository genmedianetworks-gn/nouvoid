<?php

namespace App\Modules\Governance\Elections\Models;

use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['organization_id', 'organization_type', 'forum', 'target_term_id', 'status', 'result_method', 'registration_opens_at', 'registration_closes_at', 'voting_starts_at', 'voting_ends_at', 'minutes', 'frozen_at', 'closed_at', 'finalized_at', 'dispute_closes_at', 'ratified_at', 'held_at', 'previous_election_id', 'root_election_id', 'excluded_chapters', 'created_by'])]
class Election extends Model
{
    public const OPEN = ['draf', 'pendaftaran', 'voting', 'selesai'];

    /** Ada pemilihan organisasi ini yang belum disahkan. */
    public static function openFor(int $organizationId): bool
    {
        return self::query()->where('organization_id', $organizationId)->whereIn('status', self::OPEN)->exists();
    }

    protected function casts(): array
    {
        return [
            'registration_opens_at' => 'datetime', 'registration_closes_at' => 'datetime',
            'voting_starts_at' => 'datetime', 'voting_ends_at' => 'datetime', 'frozen_at' => 'datetime',
            'closed_at' => 'datetime', 'finalized_at' => 'datetime', 'dispute_closes_at' => 'datetime',
            'ratified_at' => 'datetime', 'held_at' => 'datetime', 'excluded_chapters' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function targetTerm(): BelongsTo
    {
        return $this->belongsTo(Term::class, 'target_term_id');
    }

    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_election_id');
    }

    public function positions(): HasMany
    {
        return $this->hasMany(ElectionPosition::class, 'election_id')->orderBy('id');
    }

    public function candidates(): HasMany
    {
        return $this->hasMany(Candidate::class, 'election_id')->orderBy('id');
    }

    public function voters(): HasMany
    {
        return $this->hasMany(ElectionVoter::class, 'election_id')->orderBy('id');
    }

    /** Panitia, sertijab, dan pengesahan selalu melekat pada pemilihan pertama. */
    public function rootId(): int
    {
        return $this->root_election_id ?? $this->id;
    }

    /** @return Builder<self> pemilihan pertama beserta lanjutannya */
    public function chain(): Builder
    {
        $root = $this->rootId();

        return self::query()->where(fn ($q) => $q->where('id', $root)->orWhere('root_election_id', $root));
    }
}
