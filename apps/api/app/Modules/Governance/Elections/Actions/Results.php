<?php

namespace App\Modules\Governance\Elections\Actions;

use App\Models\User;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Actions\Decisions;
use App\Modules\Governance\Elections\ElectionAccess;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\CommitteeMember;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionPosition;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Mufakat, pemilihan lanjutan, dan penetapan hasil. */
class Results extends Guard
{
    public function __construct(ElectionAccess $access, private readonly Decisions $decisions)
    {
        parent::__construct($access);
    }

    public static function disputeClosesAt(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDays(RuleSetting::int('elections.dispute_days'));
    }

    /** $candidateId kosong berarti mufakat gagal. */
    public function consensus(User $actor, Election $election, int $positionId, ?int $candidateId, string $note): Election
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election, $positionId, $candidateId, $note) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'selesai');
            $position = $this->position($election, $positionId);
            if ($position->state !== 'menunggu_mufakat' || $election->finalized_at !== null) {
                throw new DomainError('consensus_not_needed', 'Jabatan ini tidak menunggu mufakat.', 409);
            }
            if ($candidateId !== null && ! $this->tied($election, $position)->contains('id', $candidateId)) {
                throw new DomainError('invalid_candidate', 'Mufakat hanya atas calon yang seri atau calon tunggal.');
            }
            $before = $position->attributesToArray();
            $position->update($candidateId === null
                ? ['state' => 'mufakat_gagal', 'consensus_note' => $note]
                : ['state' => 'ditetapkan', 'method' => 'mufakat', 'winner_candidate_id' => $candidateId, 'consensus_note' => $note]);
            AuditLog::record($actor, 'election.consensus', $election, $election->organization_id, ['position' => $before]);

            return $election;
        });
    }

    /** Pemilihan lanjutan hanya untuk satu jabatan: mufakat gagal atau sengketa dikabulkan. */
    public function followUp(User $actor, Election $election, array $data): Election
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election, $data) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'selesai');
            $position = $this->position($election, (int) $data['position_id']);
            if (! in_array($position->state, ['mufakat_gagal', 'diulang'], true)) {
                throw new DomainError('invalid_transition', 'Jabatan ini tidak perlu pemilihan lanjutan.', 409);
            }
            $closes = CarbonImmutable::parse($data['registration_closes_at'])->utc();
            $starts = CarbonImmutable::parse($data['voting_starts_at'])->utc();
            $ends = CarbonImmutable::parse($data['voting_ends_at'])->utc();
            if (! ($closes->greaterThan(now()) && $closes->lessThanOrEqualTo($starts) && $starts->lessThan($ends))) {
                throw new DomainError('invalid_schedule', 'Jadwal pemilihan lanjutan tidak berurutan.');
            }

            $next = Election::query()->create($election->only(['organization_id', 'organization_type', 'forum', 'target_term_id']) + [
                'status' => 'pendaftaran', 'registration_opens_at' => now(), 'registration_closes_at' => $closes,
                'voting_starts_at' => $starts, 'voting_ends_at' => $ends, 'previous_election_id' => $election->id,
                'root_election_id' => $election->rootId(), 'created_by' => $actor->id,
            ]);
            ElectionPosition::query()->create([
                'election_id' => $next->id, 'organization_id' => $next->organization_id,
                'position_id' => $position->position_id, 'is_head' => $position->is_head, 'state' => 'menunggu',
            ]);
            // Seri: antara calon yang seri. Selain itu semua calon yang lolos dibawa, dan pendaftaran dibuka lagi.
            $carried = $position->state === 'mufakat_gagal' ? $this->tied($election, $position) : $this->passing($election, $position);
            foreach ($carried as $candidate) {
                Candidate::query()->create(['election_id' => $next->id, 'status' => 'terdaftar'] + $candidate->only([
                    'position_id', 'member_profile_id', 'chapter_id', 'vision', 'mission', 'screening_status',
                    'nominated_by', 'screened_by', 'screened_at', 'consented_at',
                ]));
            }
            $position->update(['state' => 'diteruskan', 'winner_candidate_id' => null]);
            AuditLog::record($actor, 'election.follow_up', $next, $election->organization_id);

            return $next;
        });
    }

    public function finalize(User $actor, Election $election, ?string $minutes): Election
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election, $minutes) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'selesai');
            if ($election->finalized_at !== null) {
                throw new DomainError('invalid_transition', 'Hasil sudah ditetapkan.', 409);
            }
            $positions = ElectionPosition::query()->with('position')->where('election_id', $election->id)->get();
            if ($positions->contains(fn (ElectionPosition $p) => ! in_array($p->state, ['ditetapkan', 'diteruskan'], true))) {
                throw new DomainError('positions_unresolved', 'Masih ada jabatan yang belum diputus.', 409);
            }
            if (trim((string) $minutes) === '') {
                throw new DomainError('minutes_required', 'Isi berita acara.');
            }

            $chair = CommitteeMember::query()->with('member')->where('election_id', $election->rootId())->where('role', 'ketua')->sole();
            foreach ($positions->where('state', 'ditetapkan') as $position) {
                $this->decisions->store($chair->member->user, [
                    'type' => 'hasil_pemilihan', 'organization_id' => $election->organization_id,
                    'decider_level' => $election->forum === 'munas' ? 'nasional' : 'regional',
                    'subject_type' => 'election_positions', 'subject_id' => $position->id,
                    'subject_label' => "Hasil {$election->forum}: {$position->position->name}",
                    'basis' => $minutes,
                ]);
            }

            return $this->save($actor, $election, 'election.finalized', [
                'minutes' => $minutes, 'finalized_at' => now(), 'dispute_closes_at' => self::disputeClosesAt(),
                'result_method' => $positions->contains('method', 'mufakat') ? 'mufakat' : 'suara_terbanyak',
            ]);
        });
    }

    private function position(Election $election, int $positionId): ElectionPosition
    {
        return ElectionPosition::query()->where('election_id', $election->id)->where('position_id', $positionId)->first()
            ?? throw new DomainError('invalid_position', 'Jabatan ini tidak dipilih dalam pemilihan ini.');
    }

    private function passing(Election $election, ElectionPosition $position)
    {
        return Candidate::query()->where('election_id', $election->id)->where('position_id', $position->position_id)
            ->where('screening_status', 'lolos')->orderBy('id')->get();
    }

    /** Calon di posisi teratas; calon tunggal termasuk. */
    private function tied(Election $election, ElectionPosition $position)
    {
        $tally = DB::table('votes')->where('election_id', $election->id)->where('position_id', $position->position_id)
            ->selectRaw('candidate_id, count(*) as total')->groupBy('candidate_id')->pluck('total', 'candidate_id');
        $passing = $this->passing($election, $position);
        $top = (int) ($tally->max() ?? 0);

        return $passing->filter(fn (Candidate $c) => (int) ($tally[$c->id] ?? 0) === $top)->values();
    }
}
