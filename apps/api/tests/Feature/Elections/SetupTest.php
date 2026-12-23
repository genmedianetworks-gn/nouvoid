<?php

namespace Tests\Feature\Elections;

use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Enums\MemberType;
use App\Modules\Organization\Enums\OrganizationStatus;

class SetupTest extends ElectionTestCase
{
    public function test_dewan_pengawas_creates_munas_and_chair_creates_musda(): void
    {
        $data = $this->electionData();

        $this->api($this->chairNational, 'POST', "/organizations/{$this->national->id}/elections", $data)->assertForbidden();
        $this->api($this->supervisor, 'POST', "/organizations/{$this->west->id}/elections", $data)->assertForbidden();
        $this->api($this->headWest, 'POST', "/organizations/{$this->west->id}/elections", $data)->assertForbidden();

        $this->api($this->supervisor, 'POST', "/organizations/{$this->national->id}/elections", $data)
            ->assertCreated()->assertJsonPath('data.forum', 'munas')->assertJsonPath('data.status', 'draf')
            ->assertJsonPath('data.positions.0.position.id', $this->headPosition($this->national)->id);
        $this->api($this->chairNational, 'POST', "/organizations/{$this->west->id}/elections", $data)
            ->assertCreated()->assertJsonPath('data.forum', 'musda');
    }

    public function test_chapter_elections_and_second_open_election_are_rejected(): void
    {
        $this->api($this->chairNational, 'POST', "/organizations/{$this->chapterA->id}/elections", $this->electionData())
            ->assertStatus(422)->assertJsonPath('code', 'not_electable_level');

        $this->createElection($this->west);
        $this->api($this->chairNational, 'POST', "/organizations/{$this->west->id}/elections", $this->electionData())
            ->assertStatus(409)->assertJsonPath('code', 'election_open');
    }

    public function test_committee_is_appointed_by_the_level_above_with_a_decree(): void
    {
        $election = $this->createElection($this->national);
        $member = $this->member();
        $other = $this->member();
        $members = [
            ['member_number' => $member->member_number, 'role' => 'ketua'],
            ['member_number' => $other->member_number, 'role' => 'anggota'],
        ];

        $this->api($this->chairNational, 'POST', "/elections/{$election}/committee", ['members' => $members, 'sk_document_id' => $this->sk($this->national)->id])
            ->assertForbidden();
        $this->api($this->supervisor, 'POST', "/elections/{$election}/committee", ['members' => $members])
            ->assertStatus(422);
        $this->api($this->supervisor, 'POST', "/elections/{$election}/committee", ['members' => $members, 'sk_document_id' => $this->sk($this->west)->id])
            ->assertStatus(422)->assertJsonPath('code', 'sk_required');
        $this->api($this->supervisor, 'POST', "/elections/{$election}/committee", ['members' => $members, 'sk_document_id' => $this->sk($this->national)->id])
            ->assertOk()->assertJsonCount(2, 'data.committee');

        // Musda: ditunjuk pusat, bukan ketua regional sendiri.
        $musda = $this->createElection($this->west);
        $this->api($this->headWest, 'POST', "/elections/{$musda}/committee", ['members' => $members, 'sk_document_id' => $this->sk($this->west)->id])
            ->assertForbidden();
        $this->api($this->chairNational, 'POST', "/elections/{$musda}/committee", ['members' => $members, 'sk_document_id' => $this->sk($this->west)->id])
            ->assertOk();
    }

    public function test_only_the_committee_enters_candidates_and_eligibility_is_checked(): void
    {
        $election = $this->registrationElection($this->west);
        $committee = $this->committees[$this->west->id];
        $position = $this->headPosition($this->west);

        $member = $this->member($this->chapterB);
        $this->nominate($member->user, $election, $position, $member)->assertForbidden();

        $privater = $this->member($this->chapterB);
        $privater->forceFill(['type' => MemberType::Privater])->save();
        $inactive = $this->member($this->chapterB);
        $inactive->forceFill(['status' => MemberStatus::Suspended])->save();
        $outsider = $this->member($this->chapterEast);
        foreach ([$privater, $inactive, $outsider] as $rejected) {
            $this->nominate($committee['anggota'], $election, $position, $rejected)
                ->assertStatus(422)->assertJsonPath('code', 'candidate_not_eligible');
        }

        $this->nominate($committee['anggota'], $election, $position, $committee['ketua']->memberProfile)
            ->assertStatus(422)->assertJsonPath('code', 'candidate_not_eligible');

        $this->chapterB->update(['status' => OrganizationStatus::Arrears, 'status_reason' => 'Registrasi ulang belum dibayar.']);
        $this->nominate($committee['anggota'], $election, $position, $member)->assertStatus(422)->assertJsonPath('code', 'candidate_not_eligible');
        $this->chapterB->update(['status' => OrganizationStatus::Active]);

        $this->nominate($committee['anggota'], $election, $position, $member)->assertCreated();
        $this->nominate($committee['anggota'], $election, $position, $member)->assertStatus(409)->assertJsonPath('code', 'already_candidate');

        $this->at('2026-12-28 00:00:00');
        $this->nominate($committee['anggota'], $election, $position, $this->member($this->chapterB))
            ->assertStatus(409)->assertJsonPath('code', 'registration_closed');
    }

    public function test_screening_needs_consent_another_member_and_a_reason(): void
    {
        $election = $this->registrationElection($this->west);
        $committee = $this->committees[$this->west->id];
        $member = $this->member($this->chapterB);
        $id = $this->nominate($committee['anggota'], $election, $this->headPosition($this->west), $member)->assertCreated()->json('data.id');

        $this->api($committee['bendahara'], 'POST', "/candidates/{$id}/screen", ['decision' => 'lolos'])
            ->assertStatus(409)->assertJsonPath('code', 'consent_required');
        $this->api($committee['bendahara'], 'POST', "/candidates/{$id}/consent", ['decision' => 'bersedia'])->assertForbidden();
        $this->api($member->user, 'POST', "/candidates/{$id}/consent", ['decision' => 'bersedia'])->assertOk();
        $this->api($committee['anggota'], 'POST', "/candidates/{$id}/screen", ['decision' => 'lolos'])
            ->assertStatus(403)->assertJsonPath('code', 'screener_is_nominator');
        $this->api($member->user, 'POST', "/candidates/{$id}/screen", ['decision' => 'lolos'])->assertForbidden();
        $this->api($committee['bendahara'], 'POST', "/candidates/{$id}/screen", ['decision' => 'tidak_lolos'])
            ->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->api($committee['bendahara'], 'POST', "/candidates/{$id}/screen", ['decision' => 'tidak_lolos', 'reason' => 'Berkas kurang.'])
            ->assertOk()->assertJsonPath('data.screening_status', 'tidak_lolos');
    }

    public function test_two_consecutive_periods_is_the_limit_and_it_is_data(): void
    {
        $member = $this->member($this->chapterB);
        $position = $this->headPosition($this->west);
        foreach (['2020' => '2021', '2023' => '2024'] as $from => $to) {
            $term = $this->term($this->west, ['name' => "{$from}-{$to}", 'starts_on' => "{$from}-01-01", 'ends_on' => "{$to}-12-31", 'status' => 'selesai']);
            $this->assign($position, $term, $member, ['status' => 'selesai', 'ends_on' => "{$to}-12-31", 'is_head' => true]);
        }
        // Periode berjalan dipegang orang lain, jadi dua periode terakhirnya bukan berturut-turut lagi.
        $election = $this->registrationElection($this->west);
        $committee = $this->committees[$this->west->id];
        $this->nominate($committee['anggota'], $election, $position, $member)->assertCreated();

        $incumbent = $this->headWest->memberProfile;
        $previous = $this->term($this->west, ['name' => '2024-2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'status' => 'selesai']);
        $this->assign($position, $previous, $incumbent, ['status' => 'selesai', 'ends_on' => '2025-12-31']);
        $this->nominate($committee['anggota'], $election, $position, $incumbent)
            ->assertStatus(422)->assertJsonPath('code', 'term_limit_reached');
    }
}
