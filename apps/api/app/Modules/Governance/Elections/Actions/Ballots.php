<?php

namespace App\Modules\Governance\Elections\Actions;

use App\Models\User;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Elections\ElectionAccess;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionPosition;
use App\Modules\Governance\Elections\Models\ElectionVoter;
use App\Modules\Governance\Elections\Models\Vote;
use App\Modules\Governance\InterimRights;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Pembekuan daftar pemilih, pemberian suara, dan penutupan. */
class Ballots extends Guard
{
    public function __construct(
        ElectionAccess $access,
        private readonly Standing $standing,
        private readonly InterimRights $interim,
    ) {
        parent::__construct($access);
    }

    public function open(User $actor, Election $election): Election
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'pendaftaran');
            if (! $this->interim->handedOver($election->rootId())) {
                throw new DomainError('handover_required', 'Sertijab ke panitia harus dicatat dulu.', 409);
            }
            if (now()->lessThan($election->voting_starts_at) || now()->greaterThan($election->voting_ends_at)) {
                throw new DomainError('invalid_schedule', 'Di luar jadwal pemungutan suara.', 409);
            }
            $this->requireCandidates($election);

            // Baris chapter dikunci berurutan; pengakuan dan penugasan ketua mengunci baris yang sama.
            $chapters = Organization::query()->where('type', OrganizationType::Chapter)
                ->when($election->forum === 'musda', fn ($q) => $q->where('parent_id', $election->organization_id))
                ->orderBy('id')->lockForUpdate()->get();
            $today = EffectivePermissions::today();
            $excluded = [];
            $count = 0;
            foreach ($chapters as $chapter) {
                if (! $this->standing->hasVotingRight($chapter)) {
                    $excluded[] = ['chapter_id' => $chapter->id, 'reason' => 'Tidak aktif atau belum registrasi ulang.'];

                    continue;
                }
                $head = BoardAssignment::query()->effectiveOn($today)->where('organization_id', $chapter->id)
                    ->where('is_head', true)->with('memberProfile')->first();
                if ($head === null) {
                    $excluded[] = ['chapter_id' => $chapter->id, 'reason' => 'Belum ada ketua yang berlaku.'];

                    continue;
                }
                ElectionVoter::query()->create([
                    'election_id' => $election->id, 'chapter_id' => $chapter->id, 'regional_id' => $chapter->parent_id,
                    'head_member_profile_id' => $head->member_profile_id, 'head_user_id' => $head->memberProfile->user_id,
                ]);
                $count++;
            }
            if ($count === 0) {
                throw new DomainError('no_voters', 'Tidak ada chapter yang berhak memilih.', 409);
            }

            return $this->save($actor, $election, 'election.voting_opened', [
                'status' => 'voting', 'frozen_at' => now(), 'excluded_chapters' => $excluded,
            ]);
        });
    }

    /** @return list<int> jabatan yang sudah dipilih pemilih ini */
    public function cast(User $actor, Election $election, int $positionId, int $candidateId): array
    {
        abort_unless($this->access->canView($actor, $election), 404);
        $voter = $this->access->voter($actor, $election);
        if ($voter === null) {
            throw new DomainError('not_a_voter', 'Akun ini bukan penyalur suara yang tercatat.', 403);
        }

        try {
            return DB::transaction(function () use ($actor, $election, $voter, $positionId, $candidateId) {
                // Kunci berbagi: penutupan menunggu suara yang sedang masuk, dan sebaliknya.
                $election = Election::query()->sharedLock()->findOrFail($election->id);
                $this->requireNotHeld($election);
                if ($election->status !== 'voting' || now()->lessThan($election->voting_starts_at)
                    || now()->greaterThan($election->voting_ends_at)) {
                    throw new DomainError('voting_closed', 'Pemungutan suara tidak sedang dibuka.', 409);
                }
                $passing = $this->passing($election, $positionId);
                if (! $passing->contains('id', $candidateId)) {
                    throw new DomainError('invalid_candidate', 'Calon tidak ada pada jabatan ini.');
                }
                if ($passing->count() < 2) {
                    throw new DomainError('position_not_voted', 'Calon tunggal ditetapkan lewat mufakat.', 409);
                }
                Vote::query()->create([
                    'election_id' => $election->id, 'position_id' => $positionId,
                    'election_voter_id' => $voter->id, 'candidate_id' => $candidateId,
                ]);
                // Jejak audit sengaja tanpa calon yang dipilih.
                AuditLog::record($actor, 'election.vote_cast', $voter, $election->organization_id);

                return $this->votedPositions($voter);
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainError('already_voted', 'Chapter ini sudah memberi suara untuk jabatan ini.', 409);
        }
    }

    /** @return list<int> */
    public function votedPositions(ElectionVoter $voter): array
    {
        return Vote::query()->where('election_voter_id', $voter->id)->orderBy('position_id')->pluck('position_id')->all();
    }

    public function close(User $actor, Election $election): Election
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'voting');
            if (now()->lessThanOrEqualTo($election->voting_ends_at)) {
                throw new DomainError('voting_still_open', 'Pemungutan suara belum berakhir.', 409);
            }

            foreach (ElectionPosition::query()->where('election_id', $election->id)->get() as $position) {
                $passing = $this->passing($election, $position->position_id);
                $tally = Vote::query()->where('election_id', $election->id)->where('position_id', $position->position_id)
                    ->selectRaw('candidate_id, count(*) as total')->groupBy('candidate_id')->pluck('total', 'candidate_id');
                $top = $tally->max() ?? 0;
                $leaders = $passing->filter(fn (Candidate $c) => (int) ($tally[$c->id] ?? 0) === (int) $top);
                $decided = $passing->count() > 1 && $top > 0 && $leaders->count() === 1;
                $position->update($decided
                    ? ['state' => 'ditetapkan', 'method' => 'suara_terbanyak', 'winner_candidate_id' => $leaders->first()->id]
                    : ['state' => 'menunggu_mufakat']);
            }

            return $this->save($actor, $election, 'election.voting_closed', ['status' => 'selesai', 'closed_at' => now()]);
        });
    }

    /** @return Collection<int, Candidate> calon yang lolos screening pada jabatan itu */
    private function passing(Election $election, int $positionId): Collection
    {
        return Candidate::query()->where('election_id', $election->id)->where('position_id', $positionId)
            ->where('screening_status', 'lolos')->orderBy('id')->get();
    }

    private function requireCandidates(Election $election): void
    {
        // Calon yang menolak tidak menahan pemungutan.
        if (Candidate::query()->where('election_id', $election->id)->where('screening_status', 'menunggu')->whereNull('declined_at')->exists()) {
            throw new DomainError('screening_pending', 'Masih ada calon yang belum diperiksa.', 409);
        }
        foreach (ElectionPosition::query()->where('election_id', $election->id)->get() as $position) {
            $passing = $this->passing($election, $position->position_id);
            if ($passing->isEmpty()) {
                throw new DomainError('no_candidate', 'Ada jabatan tanpa calon yang lolos.', 409);
            }
            if ($passing->count() === 1) {
                $passing->first()->update(['status' => 'calon_tunggal']);
            }
        }
    }
}
