<?php

namespace Tests\Feature\Elections;

use App\Models\User;
use App\Modules\Commerce\ShopAccess;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Governance\Ability;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\InterimRights;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Facades\DB;

class StatusQuoTest extends ElectionTestCase
{
    private function may(User $user, Permission $permission, Organization $organization): bool
    {
        return app(EffectivePermissions::class)->allows($user, $permission, $organization);
    }

    private function able(User $user, Ability $ability, Organization $organization): bool
    {
        return app(InterimRights::class)->can($user, $ability, $organization);
    }

    public function test_handover_gives_the_committee_only_limited_rights(): void
    {
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $election = $this->registrationElection($this->west);
        $committee = $this->committees[$this->west->id];
        $this->assertFalse($this->may($committee['ketua'], Permission::PayOrgBills, $this->west));

        $this->handover($election, $this->west)->assertCreated();
        $this->assertSame('pemilihan', Term::query()->where('organization_id', $this->west->id)->orderBy('id')->value('status'));
        $this->handover($election, $this->west)->assertStatus(409)->assertJsonPath('code', 'handover_exists');

        foreach (['ketua', 'bendahara'] as $role) {
            $user = $committee[$role];
            foreach ([Permission::VerifyPayments, Permission::PayOrgBills, Permission::ViewStatusReason] as $allowed) {
                $this->assertTrue($this->may($user, $allowed, $this->west), "{$role} {$allowed->value}");
            }
            foreach ([Permission::RecordCash, Permission::ManageAssignments, Permission::ManageTerms, Permission::ManagePositions,
                Permission::ManageEvents, Permission::SellMerchandise, Permission::PublishReports, Permission::ManageDocuments,
                Permission::ScreenChapterRegistrations, Permission::ScreenChapterHeads] as $forbidden) {
                $this->assertFalse($this->may($user, $forbidden, $this->west), "{$role} {$forbidden->value}");
            }
            foreach (Ability::cases() as $ability) {
                $this->assertTrue($this->able($user, $ability, $this->west), $ability->value);
                $this->assertFalse($this->able($user, $ability, $this->east), $ability->value);
            }
            $this->assertFalse($this->may($user, Permission::PayOrgBills, $this->east));
        }
        $this->assertFalse($this->may($committee['anggota'], Permission::PayOrgBills, $this->west));

        // Pengurus lama tidak lagi bertindak.
        foreach ([$this->headWest, $treasurer] as $old) {
            $this->assertFalse($this->may($old, Permission::PayOrgBills, $this->west));
            $this->assertFalse($this->may($old, Permission::VerifyPayments, $this->west));
        }

        $this->api($committee['bendahara'], 'GET', '/me/finance')->assertOk()
            ->assertJsonPath('data.0.organization.id', $this->west->id)->assertJsonPath('data.0.can_view_book', true)
            ->assertJsonPath('data.0.can_record_cash', false)->assertJsonPath('data.0.can_submit', false);
        $this->api($committee['anggota'], 'GET', "/organizations/{$this->west->id}/accounts")->assertNotFound();
        $this->api($committee['ketua'], 'GET', '/me/permissions')->assertOk()->assertJsonPath('data.0.organization.id', $this->west->id);
    }

    public function test_interim_officers_settle_only_what_was_approved_before_and_ship_but_do_not_sell(): void
    {
        $election = $this->registrationElection($this->west);
        $treasurer = $this->committees[$this->west->id]['bendahara'];
        $expense = fn (string $decided) => (new Expense)->forceFill(['decided_at' => $decided, 'status' => 'disetujui'])
            ->setRelation('organization', $this->west)->setRelation('account', new FinancialAccount);
        $before = $expense('2026-12-20 10:00:00');
        $this->assertFalse(app(FinanceAccess::class)->canPay($treasurer, $before));

        $this->handover($election, $this->west)->assertCreated();
        $this->assertTrue(app(FinanceAccess::class)->canPay($treasurer, $before));
        $this->assertFalse(app(FinanceAccess::class)->canPay($treasurer, $expense('2026-12-23 10:00:00')));
        $this->assertTrue(app(ShopAccess::class)->canFulfil($treasurer, $this->west));
        $this->assertFalse(app(ShopAccess::class)->canSell($treasurer, $this->west));
        $this->api($treasurer, 'GET', "/organizations/{$this->west->id}/orders")->assertOk();
    }

    public function test_supervisors_stay_until_ratification_and_interim_rights_end_there(): void
    {
        $election = $this->registrationElection($this->national);
        $winner = $this->candidate($election, $this->national);
        $this->candidate($election, $this->national);
        $this->startVoting($election, $this->national);

        $this->assertTrue($this->may($this->supervisor, Permission::ReviewAppeals, $this->national));
        $this->assertTrue($this->may($this->supervisor, Permission::ManageElections, $this->national));
        $this->assertFalse($this->may($this->chairNational, Permission::ManageMembers, $this->national));

        $this->vote($this->headA, $election, $winner, $this->headPosition($this->national))->assertCreated();
        $this->closeVoting($election, $this->national)->assertOk();
        $this->finalize($election, $this->national)->assertOk();
        $this->afterDisputeWindow();
        $this->ratify($election, $this->national)->assertOk();

        $committee = $this->committees[$this->national->id];
        $this->assertFalse($this->may($committee['ketua'], Permission::VerifyPayments, $this->national));
        $this->assertFalse($this->may($this->supervisor, Permission::ReviewAppeals, $this->national));
    }

    public function test_an_expired_term_leaves_the_old_board_limited_until_handover(): void
    {
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        Term::query()->where('organization_id', $this->west->id)->update(['ends_on' => '2026-12-31']);
        $election = $this->registrationElection($this->west);
        $this->at('2027-01-03 09:00:00');

        $this->assertTrue($this->may($this->headWest, Permission::PayOrgBills, $this->west));
        $this->assertFalse($this->may($this->headWest, Permission::ManageAssignments, $this->west));
        $this->assertTrue($this->may($treasurer, Permission::VerifyPayments, $this->west));
        $this->assertFalse($this->may($treasurer, Permission::RecordCash, $this->west));
        $this->assertTrue($this->able($treasurer, Ability::PayApprovedExpense, $this->west));

        $this->handover($election, $this->west)->assertCreated();
        $this->assertFalse($this->may($this->headWest, Permission::PayOrgBills, $this->west));
        $this->assertTrue($this->may($this->committees[$this->west->id]['ketua'], Permission::PayOrgBills, $this->west));
    }

    public function test_an_expired_term_cannot_be_replaced_around_the_election(): void
    {
        Term::query()->where('organization_id', $this->west->id)->update(['ends_on' => '2026-12-31']);
        $election = $this->registrationElection($this->west);
        $this->handover($election, $this->west)->assertCreated();
        $this->at('2027-01-03 09:00:00');

        $this->api($this->chairNational, 'POST', "/organizations/{$this->west->id}/head", [
            'member_number' => $this->member($this->chapterA)->member_number,
            'term' => ['name' => 'Baru', 'starts_on' => '2027-01-01', 'ends_on' => '2029-12-31'],
            'mandate_basis' => 'SK contoh',
        ])->assertStatus(409)->assertJsonPath('code', 'election_open');
        $target = DB::table('elections')->where('id', $election)->value('target_term_id');
        $this->api($this->chairNational, 'POST', "/terms/{$target}/activate")->assertStatus(409)->assertJsonPath('code', 'election_open');
        $this->api($this->chairNational, 'POST', "/terms/{$target}/assignments", [
            'position_id' => $this->position($this->west, null)->id, 'member_number' => $this->member($this->chapterA)->member_number, 'mandate_basis' => 'SK contoh',
        ])->assertStatus(409)->assertJsonPath('code', 'term_reserved');
    }

    public function test_munas_chair_covers_a_region_whose_term_expired(): void
    {
        Term::query()->where('organization_id', $this->east->id)->update(['ends_on' => '2026-12-31']);
        $election = $this->createElection($this->national);
        $committee = $this->formCommittee($election, $this->national);
        $this->assertFalse($this->may($committee['ketua'], Permission::VerifyPayments, $this->east));

        $this->at('2027-01-03 09:00:00');
        $this->assertTrue($this->may($committee['ketua'], Permission::VerifyPayments, $this->east));
        $this->assertTrue($this->able($committee['ketua'], Ability::ViewBook, $this->east));
        $this->assertFalse($this->may($committee['ketua'], Permission::ManageAssignments, $this->east));
        $this->assertFalse($this->may($committee['ketua'], Permission::RecordCash, $this->east));
        $this->assertFalse($this->may($committee['ketua'], Permission::VerifyPayments, $this->west));
        $this->assertFalse($this->may($committee['bendahara'], Permission::VerifyPayments, $this->east));
    }

    public function test_musda_stops_while_the_national_board_is_in_status_quo(): void
    {
        [$musda] = [$this->registrationElection($this->west)];
        $first = $this->candidate($musda, $this->west);
        $this->candidate($musda, $this->west);
        $position = $this->headPosition($this->west);
        $this->startVoting($musda, $this->west);
        $this->vote($this->headA, $musda, $first, $position)->assertCreated();

        $this->at('2026-12-22 11:00:00');
        $munas = $this->registrationElection($this->national, [
            'registration_closes_at' => '2027-01-10T23:00:00+07:00',
            'voting_starts_at' => '2027-01-11T08:00:00+07:00', 'voting_ends_at' => '2027-01-11T17:00:00+07:00',
        ]);
        $first_national = $this->candidate($munas, $this->national);
        $this->candidate($munas, $this->national);
        $this->at('2026-12-28 12:00:00');
        $this->handover($munas, $this->national)->assertCreated();

        $this->vote($this->headB, $musda, $first, $position)->assertStatus(409)->assertJsonPath('code', 'musda_on_hold');
        $this->closeVoting($musda, $this->west)->assertStatus(409)->assertJsonPath('code', 'musda_on_hold');
        $this->api($this->chairNational, 'POST', "/organizations/{$this->east->id}/elections", $this->electionData())->assertStatus(403);
        $this->api($this->committees[$this->west->id]['ketua'], 'POST', "/elections/{$musda}/resume", ['voting_ends_at' => '2027-02-01T17:00:00+07:00'])
            ->assertStatus(409)->assertJsonPath('code', 'musda_on_hold');

        $this->at('2027-01-11 09:00:00');
        $this->openVoting($munas, $this->national)->assertOk();
        $this->vote($this->headA, $munas, $first_national, $this->headPosition($this->national))->assertCreated();
        $this->at('2027-01-11 18:00:00');
        $this->api($this->committees[$this->national->id]['ketua'], 'POST', "/elections/{$munas}/close-voting")->assertOk();
        $this->finalize($munas, $this->national)->assertOk();
        $this->at('2027-01-15 09:00:00');
        $this->ratify($munas, $this->national)->assertOk();

        $this->vote($this->headB, $musda, $first, $position)->assertStatus(409)->assertJsonPath('code', 'musda_on_hold');
        $this->api($this->committees[$this->west->id]['ketua'], 'POST', "/elections/{$musda}/resume", ['voting_ends_at' => '2027-01-20T17:00:00+07:00'])->assertOk();
        $this->vote($this->headB, $musda, $first, $position)->assertCreated();
        $this->vote($this->headA, $musda, $first, $position)->assertStatus(409)->assertJsonPath('code', 'already_voted');
        $this->assertSame(2, DB::table('votes')->where('election_id', $musda)->count());
    }
}
