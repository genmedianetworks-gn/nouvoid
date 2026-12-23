<?php

namespace App\Modules\Governance\Elections;

use App\Models\User;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\CommitteeMember;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionPosition;
use App\Modules\Governance\Elections\Models\ElectionVoter;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\Decision;
use App\Support\DomainError;
use Carbon\CarbonImmutable;

/** Sengketa hasil memakai decisions dan appeals 6A: satu keputusan per jabatan yang ditetapkan. */
class ElectionDisputes
{
    public static function is(Decision $decision): bool
    {
        return $decision->type === 'hasil_pemilihan' && $decision->subject_type === 'election_positions';
    }

    private static function election(Decision $decision): Election
    {
        return Election::query()->findOrFail(ElectionPosition::query()->findOrFail($decision->subject_id)->election_id);
    }

    public static function closesAt(Decision $decision): CarbonImmutable
    {
        return CarbonImmutable::instance(self::election($decision)->dispute_closes_at)->setTimezone('Asia/Jakarta');
    }

    /** Pemilih tercatat atau calon pada pemilihan itu. */
    public function isParty(User $user, Decision $decision): bool
    {
        $election = self::election($decision);

        return ElectionVoter::query()->where('election_id', $election->id)->where('head_user_id', $user->id)->exists()
            || Candidate::query()->where('election_id', $election->id)->whereHas('member', fn ($q) => $q->where('user_id', $user->id))->exists();
    }

    /** @return list<int> jabatan pemilihan yang keputusannya boleh dilihat user sebagai pihak atau panitia */
    public function positionsOf(User $user): array
    {
        $voted = ElectionVoter::query()->where('head_user_id', $user->id)->pluck('election_id');
        $stood = Candidate::query()->whereHas('member', fn ($q) => $q->where('user_id', $user->id))->pluck('election_id');
        $seats = CommitteeMember::query()->whereHas('member', fn ($q) => $q->where('user_id', $user->id))->pluck('election_id');
        $ids = $voted->merge($stood)->merge($seats)
            ->merge(Election::query()->whereIn('root_election_id', $seats)->pluck('id'));

        return ElectionPosition::query()->whereIn('election_id', $ids)->pluck('id')->all();
    }

    /** Panitia dan calon berkepentingan atas hasilnya. */
    public function isInterested(User $user, Decision $decision): bool
    {
        $election = self::election($decision);

        return CommitteeMember::query()->where('election_id', $election->rootId())->whereHas('member', fn ($q) => $q->where('user_id', $user->id))->exists()
            || Candidate::query()->where('election_id', $election->id)->whereHas('member', fn ($q) => $q->where('user_id', $user->id))->exists();
    }

    /** Sengketa dikabulkan: jabatan itu diulang lewat pemilihan lanjutan (keputusan 6B-13). */
    public function reopen(Decision $decision, User $reviewer): void
    {
        $position = ElectionPosition::query()->lockForUpdate()->findOrFail($decision->subject_id);
        $election = self::election($decision);
        if ($election->status === 'disahkan') {
            throw new DomainError('already_ratified', 'Hasil sudah disahkan.', 409);
        }
        $before = $position->attributesToArray();
        $position->update(['state' => 'diulang', 'winner_candidate_id' => null]);
        AuditLog::record($reviewer, 'election.result_overturned', $election, $election->organization_id, ['position' => $before]);
    }
}
