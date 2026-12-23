<?php

namespace Tests\Feature\Elections;

use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Term;
use Illuminate\Support\Facades\DB;

class ResultTest extends ElectionTestCase
{
    public function test_nothing_is_assigned_before_ratification_and_ratification_installs_the_new_term(): void
    {
        $oldTerm = $this->term_id($this->west, 'aktif');
        [$election, $winner, $loser] = $this->finalizedElection($this->west);

        $this->assertSame(0, BoardAssignment::query()->where('election_id', $election)->count());
        $this->assertSame(1, Term::query()->where('organization_id', $this->west->id)->where('status', 'draf')->count());
        $this->ratify($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'dispute_window_open');
        $chair = $this->committees[$this->west->id]['ketua'];
        $this->api($chair, 'GET', "/elections/{$election}")->assertJsonPath('data.can_ratify', false);

        $this->afterDisputeWindow();
        $this->api($chair, 'GET', "/elections/{$election}")->assertJsonPath('data.can_ratify', true);
        $this->ratify($election, $this->west, $this->committees[$this->west->id]['bendahara'])->assertForbidden();
        $this->ratify($election, $this->west, $this->chairNational)->assertForbidden();
        $this->ratify($election, $this->west)->assertOk()->assertJsonPath('data.status', 'disahkan');

        $assignment = BoardAssignment::query()->where('election_id', $election)->sole();
        $this->assertSame($this->headPosition($this->west)->id, $assignment->position_id);
        $this->assertSame(DB::table('candidates')->where('id', $winner)->value('member_profile_id'), $assignment->member_profile_id);
        $this->assertSame('selesai', Term::query()->findOrFail($oldTerm)->status);
        $this->assertSame(1, Term::query()->where('organization_id', $this->west->id)->where('status', 'aktif')->count());
        $this->assertSame('2027-01-02', Term::query()->findOrFail($assignment->term_id)->starts_on->toDateString());
        $this->assertSame(['terpilih', 'tidak_terpilih'], [
            DB::table('candidates')->where('id', $winner)->value('status'), DB::table('candidates')->where('id', $loser)->value('status'),
        ]);
        $this->assertFalse(BoardAssignment::query()->effectiveOn('2027-01-02')->whereKey(
            BoardAssignment::query()->where('term_id', $oldTerm)->value('id'))->exists());
        $this->handover($election, $this->west, 'ke_pengurus_baru')->assertCreated();
        $this->assertSame(['ke_panitia', 'ke_pengurus_baru'], DB::table('handovers')->orderBy('id')->pluck('type')->all());
    }

    public function test_a_tie_is_settled_by_consensus_recorded_in_the_minutes(): void
    {
        $election = $this->registrationElection($this->west);
        $first = $this->candidate($election, $this->west);
        $second = $this->candidate($election, $this->west);
        $position = $this->headPosition($this->west);
        $this->startVoting($election, $this->west);
        $this->vote($this->headA, $election, $first, $position)->assertCreated();
        $this->vote($this->headB, $election, $second, $position)->assertCreated();
        $this->closeVoting($election, $this->west)->assertOk()->assertJsonPath('data.positions.0.state', 'menunggu_mufakat');

        $this->finalize($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'positions_unresolved');
        $this->consensus($election, $this->west, $position, $second)->assertOk()->assertJsonPath('data.positions.0.method', 'mufakat');
        $this->api($this->committees[$this->west->id]['ketua'], 'POST', "/elections/{$election}/finalize", [])
            ->assertStatus(422)->assertJsonPath('code', 'minutes_required');
        $this->finalize($election, $this->west)->assertOk()->assertJsonPath('data.result_method', 'mufakat');
    }

    public function test_a_single_candidate_is_not_voted_and_is_settled_by_consensus(): void
    {
        $election = $this->registrationElection($this->west);
        $only = $this->candidate($election, $this->west);
        $position = $this->headPosition($this->west);
        $this->startVoting($election, $this->west);

        $this->assertSame('calon_tunggal', DB::table('candidates')->where('id', $only)->value('status'));
        $this->vote($this->headA, $election, $only, $position)->assertStatus(409)->assertJsonPath('code', 'position_not_voted');
        $this->closeVoting($election, $this->west)->assertOk()->assertJsonPath('data.positions.0.state', 'menunggu_mufakat');
        $this->consensus($election, $this->west, $position, $only)->assertOk();
        $this->finalize($election, $this->west)->assertOk();
    }

    public function test_consensus_is_refused_when_the_vote_already_decided(): void
    {
        [$election, , $loser] = $this->finalizedElection($this->west);
        $this->consensus($election, $this->west, $this->headPosition($this->west), $loser)->assertStatus(409);
    }

    public function test_failed_consensus_leads_to_a_follow_up_election_for_that_position_only(): void
    {
        $election = $this->registrationElection($this->west);
        $first = $this->candidate($election, $this->west);
        $second = $this->candidate($election, $this->west);
        $position = $this->headPosition($this->west);
        $this->startVoting($election, $this->west);
        $this->closeVoting($election, $this->west)->assertOk();
        $this->consensus($election, $this->west, $position, null)->assertOk()->assertJsonPath('data.positions.0.state', 'mufakat_gagal');

        $committee = $this->committees[$this->west->id]['ketua'];
        $followUp = $this->api($committee, 'POST', "/elections/{$election}/follow-up", [
            'position_id' => $position->id, 'registration_closes_at' => '2026-12-30T23:00:00+07:00',
            'voting_starts_at' => '2026-12-31T08:00:00+07:00', 'voting_ends_at' => '2026-12-31T17:00:00+07:00',
        ])->assertCreated()->assertJsonPath('data.status', 'pendaftaran')->json('data.id');
        $this->finalize($election, $this->west)->assertOk();

        $candidates = DB::table('candidates')->where('election_id', $followUp)->orderBy('id')->get();
        $this->assertCount(2, $candidates);
        $this->assertSame([], array_intersect([$first, $second], $candidates->pluck('id')->all()));

        $this->afterDisputeWindow();
        $this->ratify($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'results_not_final');

        $this->at('2026-12-31 09:00:00');
        $this->openVoting($followUp, $this->west)->assertOk();
        $this->vote($this->headA, $followUp, $candidates[1]->id, $position)->assertCreated();
        $this->at('2026-12-31 18:00:00');
        $this->api($committee, 'POST', "/elections/{$followUp}/close-voting")->assertOk();
        $this->finalize($followUp, $this->west)->assertOk();
        $this->at('2027-01-04 09:00:00');
        $this->ratify($election, $this->west)->assertOk();

        $this->assertSame($candidates[1]->member_profile_id,
            BoardAssignment::query()->where('election_id', $followUp)->sole()->member_profile_id);
        $this->assertSame(['disahkan', 'disahkan'], DB::table('elections')->orderBy('id')->pluck('status')->all());
    }

    public function test_a_dispute_is_an_appeal_reviewed_by_dewan_pengawas(): void
    {
        [$election] = $this->finalizedElection($this->west);
        $committee = $this->committees[$this->west->id]['ketua'];
        $decision = DB::table('decisions')->where('type', 'hasil_pemilihan')->sole();
        $this->assertSame($committee->id, $decision->decided_by);

        $this->api($this->memberUser($this->chapterA), 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'Keberatan.'])->assertStatus(404);
        $appeal = $this->api($this->headB, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'Keberatan.'])
            ->assertCreated()->json('data.id');
        $this->afterDisputeWindow();
        $this->ratify($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'appeal_open');

        foreach ([$committee, $this->headB, $this->chairNational] as $forbidden) {
            $this->assertContains($this->api($forbidden, 'POST', "/appeals/{$appeal}/decide", ['result' => 'ditolak', 'note' => 'x'])->status(), [403, 404]);
        }
        $this->api($this->supervisor, 'POST', "/appeals/{$appeal}/decide", ['result' => 'ditolak', 'note' => 'Tidak terbukti.'])->assertOk();
        $this->ratify($election, $this->west)->assertOk();
    }

    public function test_a_granted_appeal_repeats_that_position_and_late_appeals_are_refused(): void
    {
        [$election] = $this->finalizedElection($this->west);
        $decision = DB::table('decisions')->where('type', 'hasil_pemilihan')->sole();
        $appeal = $this->api($this->headB, 'POST', "/decisions/{$decision->id}/appeals", ['reason' => 'Keberatan.'])->assertCreated()->json('data.id');
        $this->api($this->supervisor, 'POST', "/appeals/{$appeal}/decide", ['result' => 'dikabulkan', 'note' => 'Terbukti.'])->assertOk();

        $this->afterDisputeWindow();
        $this->ratify($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'results_not_final');
        $this->assertSame('diulang', DB::table('election_positions')->where('election_id', $election)->value('state'));

        [$late] = $this->finalizedElection($this->east);
        $lateDecision = DB::table('decisions')->where('type', 'hasil_pemilihan')->orderByDesc('id')->value('id');
        $this->at('2027-01-20 09:00:00');
        $this->api($this->headEast, 'POST', "/decisions/{$lateDecision}/appeals", ['reason' => 'Terlambat.'])
            ->assertStatus(409)->assertJsonPath('code', 'appeal_expired');
    }

    public function test_munas_installs_the_national_board(): void
    {
        [$election] = $this->finalizedElection($this->national);
        $this->afterDisputeWindow();
        $this->ratify($election, $this->national)->assertOk();
        $this->assertSame($this->national->id, BoardAssignment::query()->where('election_id', $election)->sole()->organization_id);
    }
}
