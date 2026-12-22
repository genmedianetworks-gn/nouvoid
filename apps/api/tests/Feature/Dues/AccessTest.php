<?php

namespace Tests\Feature\Dues;

class AccessTest extends DuesTestCase
{
    public function test_chapter_amounts_reach_only_the_central_board_the_receiving_regional_and_that_head(): void
    {
        $headA = $this->officer($this->chapterA, 'ketua_chapter');
        $treasurerA = $this->officer($this->chapterA, 'bendahara_chapter');
        $headB = $this->officer($this->chapterB, 'ketua_chapter');
        $this->generate('chapter');
        $invoice = $this->subscription($this->chapterA)->invoice_id;
        $ids = fn ($response) => collect($response->json('data'))->pluck('organization.id')->sort()->values()->all();
        $all = [$this->chapterA->id, $this->chapterB->id, $this->chapterEast->id];

        $this->assertSame($all, $ids($this->fetch($this->officer($this->national, 'ketua_pusat'), '/dues/chapter-subscriptions')));
        $this->assertSame([$this->chapterA->id, $this->chapterB->id], $ids($this->fetch($this->officer($this->west, 'ketua_regional'), '/dues/chapter-subscriptions')));
        $this->assertSame([$this->chapterEast->id], $ids($this->fetch($this->officer($this->east, 'bendahara_regional'), '/dues/chapter-subscriptions')));
        $this->assertSame([$this->chapterA->id], $ids($this->fetch($headA, '/dues/chapter-subscriptions')));
        $this->assertSame([$this->chapterB->id], $ids($this->fetch($headB, '/dues/chapter-subscriptions')));

        foreach ([$treasurerA, $this->member($this->chapterA)->user] as $outsider) {
            $this->fetch($outsider, '/dues/chapter-subscriptions')->assertOk()->assertJsonPath('data', []);
            $this->fetch($outsider, '/me/dues')->assertJsonMissing(['id' => $invoice]);
            $this->fetch($outsider, "/invoices/{$invoice}")->assertNotFound();
        }
        foreach ([$headB, $this->officer($this->east, 'ketua_regional')] as $outsider) {
            $this->fetch($outsider, "/invoices/{$invoice}")->assertNotFound();
        }
        $this->fetch($headA, "/dues/chapter-subscriptions?regional_id={$this->east->id}")->assertJsonPath('data', []);
    }

    public function test_regional_dues_are_listed_per_regional_and_month_never_summed(): void
    {
        $this->generate('regional');
        $rows = $this->fetch($this->officer($this->national, 'bendahara_pusat'), '/dues/regional?month=2026-12')->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(
            [[$this->west->id, 300_000, '2026-12'], [$this->east->id, 400_000, '2026-12']],
            array_map(fn ($row) => [$row['organization']['id'], $row['amount'], $row['period']], $rows),
        );
        $this->fetch($this->officer($this->west, 'ketua_regional'), '/dues/regional')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.organization.id', $this->west->id);
        $this->fetch($this->officer($this->chapterA, 'ketua_chapter'), '/dues/regional')->assertJsonPath('data', []);
    }

    public function test_renewal_list_is_for_that_chapter_head_and_treasurer(): void
    {
        $this->member($this->chapterA);
        $this->at('2027-01-05 09:00:00');
        $this->generate('member');
        $path = "/organizations/{$this->chapterA->id}/membership-renewals";

        $this->fetch($this->officer($this->chapterA, 'bendahara_chapter'), $path)->assertOk()->assertJsonPath('data.0.amount', 50_000);
        $this->fetch($this->officer($this->chapterB, 'ketua_chapter'), $path)->assertForbidden();
        $this->fetch($this->member($this->chapterA)->user, $path)->assertForbidden();
    }

    public function test_only_the_central_chair_can_waive_with_a_reason_and_without_money_in(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $chair = $this->officer($this->national, 'ketua_pusat');
        $this->generate('chapter');
        $due = $this->subscription($this->chapterA);
        $path = "/dues/chapter-subscriptions/{$due->id}/waive";

        $this->send($this->officer($this->west, 'ketua_regional'), $path, ['reason' => 'x'])->assertForbidden();
        $this->send($head, $path, ['reason' => 'x'])->assertForbidden();
        $this->send($chair, $path)->assertUnprocessable();

        $this->at('2027-02-01 00:30:00');
        $this->evaluate();
        $this->send($chair, $path, ['reason' => 'Terdampak banjir.'])->assertOk()->assertJsonPath('data.status', 'dibebaskan');
        $this->assertSame('aktif', $this->chapterA->fresh()->status->value);
        $this->assertSame('batal', $due->invoice->fresh()->status->value);
        $this->assertTrue($this->hasVote($this->chapterA));
        $this->send($chair, $path, ['reason' => 'Lagi.'])->assertConflict()->assertJsonPath('code', 'dues_not_waivable');

        $headB = $this->officer($this->chapterB, 'ketua_chapter');
        $other = $this->subscription($this->chapterB);
        $this->upload($headB, $other->invoice_id);
        $this->send($chair, "/dues/chapter-subscriptions/{$other->id}/waive", ['reason' => 'x'])
            ->assertConflict()->assertJsonPath('code', 'payment_in_progress');
    }
}
