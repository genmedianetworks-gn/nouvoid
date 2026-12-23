<?php

namespace Tests\Feature\Elections;

use App\Modules\Membership\Enums\MemberType;
use App\Modules\Organization\Enums\OrganizationStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class VotingTest extends ElectionTestCase
{
    /** @return array{int, int, int} */
    private function voting(): array
    {
        $election = $this->registrationElection($this->west);
        $first = $this->candidate($election, $this->west);
        $second = $this->candidate($election, $this->west);
        $this->startVoting($election, $this->west);

        return [$election, $first, $second];
    }

    public function test_voting_cannot_open_before_handover_or_with_unscreened_candidates(): void
    {
        $election = $this->registrationElection($this->west);
        $committee = $this->committees[$this->west->id];
        $this->at('2026-12-28 09:00:00');
        $this->openVoting($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'handover_required');
        $this->handover($election, $this->west)->assertCreated();
        $this->openVoting($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'no_candidate');

        $this->at('2026-12-27 09:00:00');
        $member = $this->member($this->chapterB);
        $this->nominate($committee['anggota'], $election, $this->headPosition($this->west), $member)->assertCreated();
        $this->at('2026-12-28 09:00:00');
        $this->openVoting($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'screening_pending');
    }

    public function test_the_frozen_list_holds_only_this_regions_eligible_chapters(): void
    {
        $inactive = $this->chapterB;
        $election = $this->registrationElection($this->west);
        $this->candidate($election, $this->west, $this->member($this->chapterA));
        $inactive->update(['status' => OrganizationStatus::Suspended, 'status_reason' => 'Contoh.']);
        $this->startVoting($election, $this->west);

        $voters = $this->api($this->committees[$this->west->id]['ketua'], 'GET', "/elections/{$election}/voters")->assertOk();
        $this->assertSame([$this->chapterA->id], array_column(array_column($voters->json('data'), 'chapter'), 'id'));
        $this->assertSame([$inactive->id], array_column(array_column($voters->json('meta.excluded'), 'chapter'), 'id'));
    }

    public function test_only_the_recorded_head_account_votes_once_even_after_being_replaced(): void
    {
        [$election, $first, $second] = $this->voting();
        $position = $this->headPosition($this->west);

        $this->vote($this->memberUser(), $election, $first, $position)->assertStatus(403)->assertJsonPath('code', 'not_a_voter');
        $privater = $this->member($this->chapterA);
        $privater->forceFill(['type' => MemberType::Privater])->save();
        $this->vote($privater->user, $election, $first, $position)->assertStatus(403)->assertJsonPath('code', 'not_a_voter');
        $this->vote($this->headEast, $election, $first, $position)->assertStatus(404);

        // Ketua chapter A diganti sesudah daftar dibekukan: hak suara tetap pada yang tercatat.
        DB::table('board_assignments')->where('organization_id', $this->chapterA->id)->update(['status' => 'selesai', 'ends_on' => '2026-12-28']);
        $replacement = $this->officer($this->chapterA, 'ketua_chapter');
        $this->vote($replacement, $election, $first, $position)->assertStatus(403);

        $this->vote($this->headA, $election, $first, $position)->assertCreated()->assertJsonPath('data.sudah_memilih', [$position->id]);
        $this->vote($this->headA, $election, $second, $position)->assertStatus(409)->assertJsonPath('code', 'already_voted');
        $this->assertSame(1, DB::table('votes')->count());
    }

    public function test_the_database_refuses_a_second_or_edited_vote(): void
    {
        [$election, $first] = $this->voting();
        $this->vote($this->headA, $election, $first, $this->headPosition($this->west))->assertCreated();
        $vote = (array) DB::table('votes')->first();
        unset($vote['id']);

        foreach ([
            fn () => DB::table('votes')->insert($vote),
            fn () => DB::table('votes')->update(['created_at' => now()]),
            fn () => DB::table('votes')->delete(),
            fn () => DB::table('election_voters')->delete(),
        ] as $forbidden) {
            try {
                DB::transaction($forbidden);
                $this->fail('Database menerima perubahan yang dilarang.');
            } catch (QueryException) {
                $this->assertSame(1, DB::table('votes')->count());
            }
        }
    }

    public function test_nothing_about_the_tally_leaks_while_voting(): void
    {
        [$election, $first] = $this->voting();
        $position = $this->headPosition($this->west);
        $sent = $this->vote($this->headA, $election, $first, $position)->assertCreated();
        $this->assertStringNotContainsString('candidate', $sent->getContent());

        $committee = $this->committees[$this->west->id]['ketua'];
        foreach ([$committee, $this->headA, $this->supervisor, $this->chairNational] as $viewer) {
            $this->results($viewer, $election)->assertStatus(403)->assertJsonPath('code', 'results_sealed');
            foreach (["/elections/{$election}", "/elections/{$election}/candidates", "/elections/{$election}/voters"] as $path) {
                $body = $this->api($viewer, 'GET', $path)->assertOk()->getContent();
                $this->assertDoesNotMatchRegularExpression('/"(votes|suara|choice|terpilih|winner_candidate_id)"\s*:\s*[0-9\[{]/', $body);
                $this->assertStringNotContainsString('"status":"terpilih"', $body);
            }
        }
        $this->api($committee, 'GET', "/elections/{$election}")->assertJsonPath('data.voted_count', 1);
        $this->api($this->headA, 'GET', "/elections/{$election}")->assertJsonPath('data.voted_count', null)
            ->assertJsonPath('data.sudah_memilih', [$position->id]);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'election.vote%')
            ->whereRaw("after::text like '%candidate%'")->count());
    }

    public function test_totals_open_to_committee_then_choices_to_members_after_finalize(): void
    {
        [$election, $first] = $this->voting();
        $this->vote($this->headA, $election, $first, $this->headPosition($this->west))->assertCreated();
        $committee = $this->committees[$this->west->id]['ketua'];

        $this->api($committee, 'POST', "/elections/{$election}/close-voting")->assertStatus(409)->assertJsonPath('code', 'voting_still_open');
        $this->closeVoting($election, $this->west)->assertOk();
        $this->vote($this->headB, $election, $first, $this->headPosition($this->west))->assertStatus(409)->assertJsonPath('code', 'voting_closed');

        $this->results($this->headA, $election)->assertStatus(403);
        $sealed = $this->results($committee, $election)->assertOk();
        $this->assertSame(1, $sealed->json('data.positions.0.candidates.0.votes'));
        $this->assertNull($sealed->json('data.choices'));

        $this->finalize($election, $this->west)->assertOk();
        $this->results($this->headA, $election)->assertOk()
            ->assertJsonPath('data.choices.0.chapter.id', $this->chapterA->id)
            ->assertJsonPath('data.choices.0.candidate_id', $first);
        $this->results($this->headEast, $election)->assertStatus(404);
    }

    public function test_voting_outside_the_window_is_refused(): void
    {
        [$election, $first] = $this->voting();
        $this->at('2026-12-29 17:00:01');
        $this->vote($this->headA, $election, $first, $this->headPosition($this->west))->assertStatus(409)->assertJsonPath('code', 'voting_closed');
    }
}
