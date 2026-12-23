<?php

namespace App\Modules\Governance\Elections\Http;

use App\Models\User;
use App\Modules\Governance\Elections\Actions\Ballots;
use App\Modules\Governance\Elections\ElectionAccess;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\CommitteeMember;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionPosition;
use App\Modules\Governance\Elections\Models\ElectionVoter;
use App\Modules\Governance\Elections\Models\Handover;
use App\Modules\Governance\Elections\Models\Vote;
use App\Modules\Governance\Http\GovernanceResource;
use App\Modules\Governance\InterimRights;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Bentuk keluaran pemilihan. Selama pemungutan tidak ada hitungan, pilihan, atau pemenang di sini;
 * aturan siapa melihat apa hanya ada di API, client mengikuti can_*.
 */
class ElectionResource
{
    public function __construct(
        private readonly ElectionAccess $access,
        private readonly Ballots $ballots,
        private readonly InterimRights $interim,
    ) {}

    public static function time(?CarbonInterface $moment): ?string
    {
        return $moment?->copy()->setTimezone('Asia/Jakarta')->toIso8601String();
    }

    public function election(Election $election, User $user): array
    {
        $election->loadMissing(['organization', 'targetTerm']);
        $seat = $this->access->seat($user, $election);
        $committee = $seat !== null;
        $chair = $seat?->role === 'ketua';
        $voter = $this->access->voter($user, $election);
        $organizer = $this->access->canOrganize($user, $election->organization);
        $held = $election->held_at !== null;
        $status = $election->status;
        $root = $election->root_election_id === null;
        $open = ! $held;
        $handedOver = $this->interim->handedOver($election->rootId());
        $finalized = $election->finalized_at !== null;
        $voting = $status === 'voting' && now()->greaterThanOrEqualTo($election->voting_starts_at)
            && now()->lessThanOrEqualTo($election->voting_ends_at);

        return [
            'id' => $election->id, 'forum' => $election->forum, 'status' => $status,
            'organization' => GovernanceResource::organization($election->organization),
            'target_term' => GovernanceResource::term($election->targetTerm),
            'previous_election_id' => $election->previous_election_id, 'root_election_id' => $election->root_election_id,
            'follow_up_ids' => $election->chain()->where('id', '!=', $election->id)->whereNotNull('root_election_id')->orderBy('id')->pluck('id')->all(),
            'registration_opens_at' => self::time($election->registration_opens_at),
            'registration_closes_at' => self::time($election->registration_closes_at),
            'voting_starts_at' => self::time($election->voting_starts_at),
            'voting_ends_at' => self::time($election->voting_ends_at),
            'on_hold' => $held, 'result_method' => $election->result_method,
            'finalized_at' => self::time($election->finalized_at),
            'dispute_closes_at' => self::time($election->dispute_closes_at),
            'ratified_at' => self::time($election->ratified_at),
            'minutes' => $finalized || $committee ? $election->minutes : null,
            'positions' => ElectionPosition::query()->with('position')->where('election_id', $election->id)->orderBy('id')->get()
                ->map(fn (ElectionPosition $p) => $this->position($p, $finalized || ($committee && $status === 'selesai')))->all(),
            'committee' => CommitteeMember::query()->with('member')->where('election_id', $election->rootId())->orderBy('id')->get()
                ->map(fn (CommitteeMember $m) => ['name' => $m->member->full_name, 'role' => $m->role, 'sk_document_id' => $m->sk_document_id])->all(),
            'voter_count' => $election->frozen_at === null ? null : ElectionVoter::query()->where('election_id', $election->id)->count(),
            // Panitia hanya melihat berapa pemilih yang sudah memberi suara.
            'voted_count' => $committee && $election->frozen_at !== null
                ? Vote::query()->where('election_id', $election->id)->distinct()->count('election_voter_id') : null,
            'sudah_memilih' => $voter ? $this->ballots->votedPositions($voter) : null,
            'can_form_committee' => $organizer && $root && $open && (in_array($status, ['draf', 'pendaftaran'], true)
                || ($election->forum === 'musda' && $status !== 'disahkan')),
            'can_delete' => $organizer && $root && $status === 'draf',
            'can_update' => $committee && $open && in_array($status, ['draf', 'pendaftaran'], true),
            'can_open_registration' => $committee && $open && $status === 'draf',
            'can_nominate' => $committee && $open && $status === 'pendaftaran'
                && now()->betweenIncluded($election->registration_opens_at, $election->registration_closes_at),
            'can_handover_to_committee' => $chair && $open && $root && $status === 'pendaftaran' && ! $handedOver,
            'can_open_voting' => $committee && $open && $status === 'pendaftaran' && $handedOver
                && now()->betweenIncluded($election->voting_starts_at, $election->voting_ends_at),
            'can_vote' => $voter !== null && $open && $voting,
            'can_close_voting' => $committee && $open && $status === 'voting' && now()->greaterThan($election->voting_ends_at),
            'can_settle' => $committee && $open && $status === 'selesai' && ! $finalized,
            'can_follow_up' => $committee && $open && $status === 'selesai'
                && ElectionPosition::query()->where('election_id', $election->id)->whereIn('state', ['mufakat_gagal', 'diulang'])->exists(),
            'can_ratify' => $chair && $open && $root && $status === 'selesai' && $finalized && now()->greaterThan($election->dispute_closes_at),
            'can_handover_to_board' => $chair && $root && $status === 'disahkan'
                && ! Handover::query()->where('election_id', $election->id)->where('type', 'ke_pengurus_baru')->exists(),
            'can_resume' => $committee && $held,
        ];
    }

    private function position(ElectionPosition $position, bool $visible): array
    {
        $winner = $visible && $position->winner_candidate_id
            ? Candidate::query()->with('member')->find($position->winner_candidate_id) : null;

        return [
            'id' => $position->id,
            'position' => ['id' => $position->position_id, 'name' => $position->position->name],
            'state' => $visible ? $position->state : null,
            'method' => $visible ? $position->method : null,
            'winner' => $winner ? ['candidate_id' => $winner->id, 'name' => $winner->member->full_name] : null,
            'consensus_note' => $visible ? $position->consensus_note : null,
        ];
    }

    public function candidate(Candidate $candidate, User $user): array
    {
        $candidate->loadMissing(['member', 'chapter', 'position', 'election']);
        $election = $candidate->election;
        $committee = $this->access->isCommittee($user, $election);
        $self = $candidate->member->user_id === $user->id;
        $open = $election->held_at === null && in_array($election->status, ['draf', 'pendaftaran'], true)
            && $candidate->screening_status === 'menunggu';

        return [
            'id' => $candidate->id, 'election_id' => $candidate->election_id,
            'position' => ['id' => $candidate->position_id, 'name' => $candidate->position->name],
            'name' => $candidate->member->full_name,
            'chapter' => GovernanceResource::organization($candidate->chapter),
            'vision' => $candidate->vision, 'mission' => $candidate->mission,
            'status' => $candidate->status, 'screening_status' => $candidate->screening_status,
            'screening_note' => $committee || $self ? $candidate->screening_note : null,
            'consent' => $candidate->consented_at ? 'bersedia' : ($candidate->declined_at ? 'menolak' : 'menunggu'),
            'is_me' => $self,
            'can_consent' => $self && $open,
            'can_screen' => $committee && $open && $election->status === 'pendaftaran' && $candidate->nominated_by !== $user->id,
        ];
    }

    public function handover(Handover $handover): array
    {
        return [
            'id' => $handover->id, 'type' => $handover->type, 'from_name' => $handover->from_name, 'to_name' => $handover->to_name,
            'handed_on' => $handover->handed_on->toDateString(), 'minutes' => $handover->minutes,
        ];
    }

    /** @return array{data: array, meta: array} */
    public function voters(Election $election): array
    {
        $rows = ElectionVoter::query()->with(['chapter', 'head'])->where('election_id', $election->id)->orderBy('chapter_id')->get();
        $names = DB::table('organizations')->whereIn('id', array_column($election->excluded_chapters ?? [], 'chapter_id'))->pluck('name', 'id');

        return [
            'data' => $rows->map(fn (ElectionVoter $v) => [
                'chapter' => GovernanceResource::organization($v->chapter), 'head_name' => $v->head->full_name,
            ])->all(),
            'meta' => [
                'frozen_at' => self::time($election->frozen_at),
                'excluded' => array_map(fn (array $row) => [
                    'chapter' => ['id' => $row['chapter_id'], 'name' => $names[$row['chapter_id']] ?? ''], 'reason' => $row['reason'],
                ], $election->excluded_chapters ?? []),
            ],
        ];
    }

    /** Sesudah ditutup: angka total untuk panitia. Sesudah ditetapkan: pilihan per chapter terbuka. */
    public function results(Election $election, bool $withChoices): array
    {
        $tally = Vote::query()->where('election_id', $election->id)->selectRaw('candidate_id, count(*) as total')
            ->groupBy('candidate_id')->pluck('total', 'candidate_id');
        $candidates = Candidate::query()->with('member')->where('election_id', $election->id)->where('screening_status', 'lolos')
            ->orderBy('id')->get()->groupBy('position_id');

        return [
            'positions' => ElectionPosition::query()->with('position')->where('election_id', $election->id)->orderBy('id')->get()
                ->map(fn (ElectionPosition $p) => $this->position($p, true) + [
                    'candidates' => ($candidates[$p->position_id] ?? collect())->map(fn (Candidate $c) => [
                        'candidate_id' => $c->id, 'name' => $c->member->full_name, 'votes' => (int) ($tally[$c->id] ?? 0),
                    ])->values()->all(),
                ])->all(),
            'choices' => $withChoices ? Vote::query()->where('votes.election_id', $election->id)
                ->join('election_voters as v', 'v.id', '=', 'votes.election_voter_id')
                ->join('organizations as o', 'o.id', '=', 'v.chapter_id')
                ->orderBy('o.name')->orderBy('votes.position_id')
                ->get(['o.id as chapter_id', 'o.name as chapter_name', 'votes.position_id', 'votes.candidate_id'])
                ->map(fn ($row) => [
                    'chapter' => ['id' => $row->chapter_id, 'name' => $row->chapter_name],
                    'position_id' => $row->position_id, 'candidate_id' => $row->candidate_id,
                ])->all() : null,
        ];
    }
}
