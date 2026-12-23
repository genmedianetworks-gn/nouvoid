<?php

namespace Tests\Feature\Events;

use App\Models\User;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Finance\Models\Invoice;
use Illuminate\Support\Facades\DB;

class SponsorshipTest extends PaidTestCase
{
    public function test_tiers_are_public_and_quota_holds(): void
    {
        $event = $this->openEvent();
        $tier = $this->tier($event, ['quota' => 1]);

        $this->guest('GET', "/events/{$event}/sponsorship-tiers")->assertOk()
            ->assertJsonPath('data.0.name', 'Utama')->assertJsonPath('data.0.remaining', 1);

        $this->record($event, $tier, ['committed_amount' => 100])->assertStatus(422)->assertJsonPath('code', 'below_tier_minimum');
        $first = $this->record($event, $tier)->assertCreated()->json('data.id');
        $second = $this->record($event, $tier, ['sponsor_name' => 'CV Kedua'])->assertCreated()->json('data.id');
        $this->post_($this->head, "/sponsorships/{$first}/agree")->assertOk();
        $this->post_($this->head, "/sponsorships/{$second}/agree")->assertStatus(409)->assertJsonPath('code', 'tier_full');
        $this->guest('GET', "/events/{$event}/sponsorship-tiers")->assertJsonPath('data.0.remaining', 0);

        $this->actAs($this->head);
        $this->patchJson("/api/v1/sponsorship-tiers/{$tier}", ['min_amount' => 1])->assertStatus(409)->assertJsonPath('code', 'tier_locked');
    }

    public function test_recorder_cannot_approve_their_own_offer(): void
    {
        $event = $this->openEvent();
        $id = $this->record($event, $this->tier($event), by: $this->head)->assertCreated()->json('data.id');

        $this->post_($this->head, "/sponsorships/{$id}/agree")->assertStatus(403)->assertJsonPath('code', 'self_approval');
    }

    public function test_money_enters_the_event_cash_only_after_the_treasurer_verifies(): void
    {
        $event = $this->openEvent();
        $general = $this->balance($this->chapterA);
        $sponsor = $this->buyer();
        [$id, $invoice] = $this->billed($event, $this->tier($event), ['account_email' => $sponsor->email]);

        $payment = $this->pay($sponsor, $invoice, ['amount' => 200_000], $this->image())->assertCreated()->json('data.id');
        $this->assertSame(0, $this->eventBalance($event));
        $this->verify($sponsor, $payment)->assertStatus(403);
        $this->verify($this->treasurer, $payment)->assertOk();

        $this->assertSame(200_000, $this->eventBalance($event));
        $this->assertSame($general, $this->balance($this->chapterA));
        $this->assertSame('diterima_sebagian', Sponsorship::query()->find($id)->status);
        $this->assertDatabaseHas('ledger_entries', ['sponsorship_id' => $id, 'category' => 'sponsor', 'amount' => 200_000]);

        $this->pay($sponsor, $invoice->refresh(), ['amount' => 400_000], $this->image())
            ->assertStatus(422)->assertJsonPath('code', 'overpayment_not_allowed');
    }

    /** Keputusan 7A-3: bendahara mengunggah untuk sponsor tanpa akun, lalu ketua yang memverifikasi. */
    public function test_a_sponsor_without_an_account_can_be_billed_and_paid(): void
    {
        $event = $this->openEvent();
        [$id, $invoice] = $this->billed($event, $this->tier($event));

        $payment = $this->pay($this->treasurer, $invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->treasurer, $payment)->assertStatus(403);
        $this->verify($this->head, $payment)->assertOk();

        $this->assertSame('lunas', Sponsorship::query()->find($id)->status);
        $this->assertSame(500_000, $this->eventBalance($event));
    }

    public function test_goods_are_recorded_apart_and_never_add_balance(): void
    {
        $event = $this->openEvent();
        $id = $this->record($event, $this->tier($event), ['kind' => 'barang_jasa'])->assertCreated()->json('data.id');
        $this->post_($this->head, "/sponsorships/{$id}/agree")->assertOk();
        $this->post_($this->treasurer, "/sponsorships/{$id}/invoice")->assertStatus(409);

        $this->post_($this->treasurer, "/sponsorships/{$id}/receipts", [
            'value' => 500_000, 'description' => 'Air minum 100 dus.', 'received_on' => '2026-12-22',
        ])->assertCreated()->assertJsonPath('data.status', 'lunas');

        $this->assertSame(0, $this->eventBalance($event));
        $this->assertSame(0, DB::table('ledger_entries')->whereNotNull('sponsorship_id')->count());
    }

    public function test_agreements_are_closed_to_outsiders(): void
    {
        $event = $this->openEvent();
        $sponsor = $this->buyer();
        $id = $this->record($event, $this->tier($event), ['account_email' => $sponsor->email])->assertCreated()->json('data.id');
        $agreement = $this->upload($this->treasurer, "/sponsorships/{$id}/agreements", ['file' => $this->image()])
            ->assertCreated()->json('data.id');
        $path = "/sponsorship-agreements/{$agreement}/url";

        foreach ([$sponsor, $this->treasurer, $this->head, $this->officer($this->national, 'ketua_pusat')] as $allowed) {
            $this->get_($allowed, $path)->assertOk();
        }
        $outsider = $this->officer($this->chapterB, 'ketua_chapter');
        foreach ([$outsider, $this->buyer(), $this->appoint($event, 'seksi')] as $denied) {
            $this->get_($denied, $path)->assertNotFound();
        }
        app('auth')->forgetGuards();
        $this->getJson("/api/v1{$path}")->assertUnauthorized();
    }

    public function test_an_unmet_benefit_is_recorded_and_visible_to_the_sponsor(): void
    {
        $event = $this->openEvent();
        $sponsor = $this->buyer();
        $id = $this->record($event, $this->tier($event), ['account_email' => $sponsor->email])->assertCreated()->json('data.id');
        $items = $this->post_($this->head, "/sponsorships/{$id}/agree")->assertOk()->json('data.deliverables');
        $this->assertCount(2, $items);

        $this->post_($this->head, "/sponsorship-deliverables/{$items[0]['id']}/decide", ['status' => 'dipenuhi'])
            ->assertStatus(422)->assertJsonPath('code', 'proof_required');
        $this->upload($this->head, "/sponsorship-deliverables/{$items[0]['id']}/decide", ['status' => 'dipenuhi', 'photo' => $this->image()])->assertOk();
        $this->post_($this->head, "/sponsorship-deliverables/{$items[1]['id']}/decide", ['status' => 'tidak_dipenuhi', 'note' => 'Acara dipersingkat.'])->assertOk();

        $mine = $this->get_($sponsor, "/me/sponsorships/{$id}")->assertOk();
        $mine->assertJsonPath('data.deliverables.0.status', 'dipenuhi')
            ->assertJsonPath('data.deliverables.1.status', 'tidak_dipenuhi')
            ->assertJsonPath('data.deliverables.1.note', 'Acara dipersingkat.')
            ->assertJsonPath('data.fund_usage.report_published', false);
        $this->get_($sponsor, "/sponsorship-deliverables/{$items[0]['id']}/proof-url")->assertOk();
    }

    /** Keputusan 7A-13: ringkasan hanya lewat akun yang ditautkan, tidak otomatis lewat email. */
    public function test_an_unlinked_sponsor_sees_nothing_and_linking_shows_old_records(): void
    {
        $event = $this->openEvent();
        $sponsor = $this->buyer();
        [$id, $invoice] = $this->billed($event, $this->tier($event), ['sponsor_email' => $sponsor->email]);

        $this->assertNull(Sponsorship::query()->find($id)->sponsor_user_id);
        $this->get_($sponsor, '/me/sponsorships')->assertOk()->assertJsonCount(0, 'data');
        $this->get_($sponsor, "/me/sponsorships/{$id}")->assertNotFound();
        $this->get_($sponsor, "/sponsorships/{$id}")->assertNotFound();
        $this->get_($sponsor, "/invoices/{$invoice->id}")->assertNotFound();

        $this->post_($this->treasurer, "/sponsorships/{$id}/sponsor-account", ['email' => $sponsor->email])->assertOk();
        $this->get_($sponsor, '/me/sponsorships')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice.id', $invoice->id);
        $this->get_($sponsor, "/invoices/{$invoice->id}")->assertOk();

        $other = User::factory()->create();
        $this->post_($this->treasurer, "/sponsorships/{$id}/sponsor-account", ['email' => $other->email])
            ->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->post_($this->treasurer, "/sponsorships/{$id}/sponsor-account", ['email' => $other->email, 'reason' => 'Ganti narahubung.'])->assertOk();
        $this->get_($sponsor, "/me/sponsorships/{$id}")->assertNotFound();
        $this->get_($sponsor, "/invoices/{$invoice->id}")->assertNotFound();
    }

    public function test_cancelling_a_paid_sponsorship_reverses_without_changing_old_entries(): void
    {
        $event = $this->openEvent();
        $tier = $this->tier($event, ['quota' => 1]);
        [$id, $invoice] = $this->billed($event, $tier);
        $payment = $this->pay($this->treasurer, $invoice, ['amount' => 300_000], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->head, $payment)->assertOk();

        $this->post_($this->head, "/sponsorships/{$id}/cancel", ['reason' => 'Sponsor mundur.'])->assertOk()->assertJsonPath('data.status', 'batal');
        $this->assertSame('batal', Invoice::query()->find($invoice->id)->status->value);
        $this->assertSame(1, DB::table('sponsorship_tiers')->where('id', $tier)->where('slots_taken', 0)->count());

        $refund = $this->get_($this->treasurer, "/events/{$event}/refunds")->assertOk()->json('data.0');
        $this->assertSame(300_000, $refund['amount']);
        $this->post_($this->treasurer, "/event-refunds/{$refund['id']}/record", [
            'amount' => 250_000, 'bank_reference' => 'TRF-1', 'refunded_on' => '2026-12-22',
        ])->assertStatus(422)->assertJsonPath('code', 'note_required');
        $this->post_($this->treasurer, "/event-refunds/{$refund['id']}/record", [
            'amount' => 250_000, 'bank_reference' => 'TRF-1', 'refunded_on' => '2026-12-22', 'note' => 'Potongan cetak spanduk sesuai perjanjian.',
        ])->assertOk();

        $this->assertSame(50_000, $this->eventBalance($event));
        $this->assertDatabaseHas('ledger_entries', ['sponsorship_id' => $id, 'amount' => 300_000, 'direction' => 'masuk']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sponsorship.cancelled', 'subject_id' => $id]);
    }

    public function test_sponsor_report_is_limited_to_the_organizer_and_central_board(): void
    {
        $event = $this->openEvent();
        [, $invoice] = $this->billed($event, $this->tier($event));
        $payment = $this->pay($this->treasurer, $invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->head, $payment)->assertOk();

        $this->get_($this->treasurer, "/sponsor-reports?event_id={$event}")->assertOk()
            ->assertJsonPath('totals.money_received', 500_000)->assertJsonPath('data.0.percent_of_event_funds', 100);
        $this->get_($this->officer($this->national, 'ketua_pusat'), "/sponsor-reports?regional_id={$this->west->id}")
            ->assertOk()->assertJsonCount(1, 'data');
        $this->get_($this->officer($this->chapterB, 'ketua_chapter'), '/sponsor-reports')->assertOk()->assertJsonCount(0, 'data');
    }
}
