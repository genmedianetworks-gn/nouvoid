<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Actions\PrizeDraws;
use App\Modules\Events\Models\EventRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Event gratis chapter A: doorprize tidak membuat invoice atau tiket. */
class DoorprizeTest extends PackageTestCase
{
    private function prize(int $event, array $data = []): TestResponse
    {
        return $this->post_($this->head, "/events/{$event}/prizes", $data + [
            'name' => 'Helm Contoh', 'quantity' => 1, 'source' => 'sumbangan', 'donor_name' => 'Siti Aminah',
            'estimated_value' => 300_000, 'draw_method' => 'aplikasi',
        ]);
    }

    private function prizeId(int $event, array $data = []): int
    {
        return $this->prize($event, $data)->assertCreated()->json('data.id');
    }

    private function draw(int $prize, array $data = [], ?string $key = null): TestResponse
    {
        return $this->post_($this->head, "/event-prizes/{$prize}/draws", $data, $key);
    }

    /** @return list<int> pendaftaran tamu */
    private function guests(int $event, int $count): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = $this->rsvp($event, '0812000001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), "Tamu{$i} Contoh Rahasia")
                ->assertCreated()->json('data.id');
        }

        return $ids;
    }

    /** Event gratis berjalan dengan sekian tamu yang sudah check-in. @return array{int, list<int>} */
    private function attended(int $count, int $absent = 0): array
    {
        $event = $this->event();
        $this->move($event, 'open');
        $ids = $this->guests($event, $count + $absent);
        $this->move($event, 'start');
        foreach (array_slice($ids, 0, $count) as $id) {
            $this->checkIn($event, ['registration_id' => $id])->assertOk();
        }

        return [$event, array_slice($ids, 0, $count)];
    }

    public function test_only_checked_in_people_can_win_and_the_draw_is_recorded(): void
    {
        [$event, $present] = $this->attended(2, 3);
        $prize = $this->prizeId($event);

        $data = $this->draw($prize)->assertCreated()->assertJsonPath('data.method', 'aplikasi')
            ->assertJsonPath('data.eligible_count', 2)->json('data');
        $this->assertContains($data['winner']['registration_id'], $present);

        $row = DB::table('prize_draws')->first();
        $this->assertSame($present, json_decode($row->eligible_ids));
        $this->assertSame($this->head->id, $row->drawn_by);
        $this->assertNotNull($row->drawn_at);
        // Siapa pun yang berwenang bisa menghitung ulang pemenangnya.
        $this->assertSame((int) $row->winner_registration_id,
            $present[PrizeDraws::pick($row->seed, $prize, 1, 1, count($present))]);
        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertSame(0, DB::table('ticket_types')->count());
    }

    public function test_nobody_checked_in_means_no_draw(): void
    {
        [$event] = $this->attended(0, 2);
        $this->draw($this->prizeId($event))->assertStatus(409)->assertJsonPath('code', 'no_eligible_participant');
    }

    public function test_a_manual_draw_only_accepts_an_eligible_winner(): void
    {
        [$event, $present] = $this->attended(1, 1);
        $prize = $this->prizeId($event, ['draw_method' => 'manual']);
        $absent = EventRegistration::query()->where('event_id', $event)->where('status', 'terdaftar')->value('id');

        $this->draw($prize)->assertStatus(422)->assertJsonPath('code', 'method_mismatch');
        $this->draw($prize, ['registration_id' => $absent])->assertStatus(422)->assertJsonPath('code', 'not_eligible');
        $this->draw($prize, ['registration_id' => $present[0]])->assertCreated()->assertJsonPath('data.method', 'manual');
        $this->assertNull(DB::table('prize_draws')->value('seed'));
    }

    public function test_an_absent_winner_is_redrawn_and_history_stays(): void
    {
        [$event] = $this->attended(3);
        $prize = $this->prizeId($event);
        $first = $this->draw($prize)->assertCreated()->json('data');
        $this->post_($this->head, "/prize-draws/{$first['id']}/redraw")->assertStatus(422);
        $second = $this->post_($this->head, "/prize-draws/{$first['id']}/redraw", ['reason' => 'Tidak ada di tempat.'])
            ->assertCreated()->assertJsonPath('data.attempt', 2)->assertJsonPath('data.eligible_count', 2)->json('data');
        $this->assertNotSame($first['winner']['registration_id'], $second['winner']['registration_id']);

        $this->assertSame(['tidak_hadir', 'menunggu'], DB::table('prize_draws')->orderBy('id')->pluck('outcome')->all());
        $this->post_($this->head, "/prize-draws/{$second['id']}/received")->assertOk()->assertJsonPath('data.outcome', 'diterima');
        $this->post_($this->head, "/prize-draws/{$second['id']}/redraw", ['reason' => 'Ulang.'])->assertStatus(409)->assertJsonPath('code', 'already_decided');
        $this->assertDatabaseHas('event_prizes', ['id' => $prize, 'status' => 'diterima']);

        // Yang sudah tidak hadir tidak ikut hadiah berikutnya, dan pemegang hadiah tidak menang dua kali.
        $next = $this->prizeId($event, ['name' => 'Jaket']);
        $this->draw($next)->assertCreated()->assertJsonPath('data.eligible_count', 1);
        $this->get_($this->head, "/events/{$event}/draws")->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_history_cannot_be_rewritten(): void
    {
        [$event] = $this->attended(2);
        $this->draw($this->prizeId($event))->assertCreated();

        $this->assertRejectedByDatabase('undian tidak bisa diubah', fn () => DB::table('prize_draws')->update(['eligible_count' => 1]));
        $this->assertRejectedByDatabase('undian tidak boleh dihapus', fn () => DB::table('prize_draws')->delete());
    }

    public function test_the_quantity_is_enforced_and_a_double_tap_draws_once(): void
    {
        [$event] = $this->attended(4);
        $prize = $this->prizeId($event, ['quantity' => 2]);
        $first = $this->draw($prize, key: 'ketuk')->assertCreated()->json('data.id');
        $this->draw($prize, key: 'ketuk')->assertOk()->assertJsonPath('data.id', $first);
        $this->draw($prize, ['unit_no' => 1])->assertStatus(409)->assertJsonPath('code', 'unit_already_drawn');
        $this->draw($prize)->assertCreated()->assertJsonPath('data.unit_no', 2);
        $this->draw($prize)->assertStatus(409)->assertJsonPath('code', 'prize_exhausted');
        $this->assertDatabaseHas('event_prizes', ['id' => $prize, 'status' => 'sudah_diundi']);
        $this->assertSame(2, DB::table('prize_draws')->distinct()->count('winner_registration_id'));
    }

    public function test_committee_members_are_not_drawn(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $seksi = $this->appoint($event, 'seksi');
        $member = $this->post_($seksi, "/events/{$event}/registrations", ['consent' => true])->assertCreated()->json('data.id');
        $this->move($event, 'start');
        $this->checkIn($event, ['registration_id' => $member])->assertOk();

        $this->draw($this->prizeId($event))->assertStatus(409)->assertJsonPath('code', 'no_eligible_participant');
    }

    public function test_only_the_organiser_manages_prizes(): void
    {
        [$event] = $this->attended(1);
        $seksi = $this->appoint($event, 'seksi');
        $this->post_($seksi, "/events/{$event}/prizes", [
            'name' => 'Kaus', 'quantity' => 1, 'source' => 'sumbangan', 'draw_method' => 'manual',
        ])->assertForbidden();
        $prize = $this->prizeId($event);
        $this->post_($seksi, "/event-prizes/{$prize}/draws")->assertStatus(403);
        $this->draw($prize)->assertCreated();
    }

    public function test_sponsor_goods_prizes_do_not_touch_cash_and_bought_prizes_are_expenses(): void
    {
        $event = $this->openEvent();
        $sponsorship = $this->record($event, $this->tier($event), ['kind' => 'barang_jasa'])->assertCreated()->json('data.id');
        $this->post_($this->head, "/sponsorships/{$sponsorship}/agree")->assertOk();
        $cash = $this->record($event, $this->tier($event, ['name' => 'Kedua']), ['sponsor_name' => 'CV Dana'])->json('data.id');

        $this->prize($event, ['source' => 'sponsor', 'sponsorship_id' => $cash, 'donor_name' => null])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_sponsorship');
        $this->prize($event, ['source' => 'sponsor', 'sponsorship_id' => $sponsorship, 'donor_name' => null, 'estimated_value' => 700_000])
            ->assertCreated();
        $this->assertSame(0, $this->eventBalance($event));

        $bought = $this->prizeId($event, ['source' => 'panitia', 'donor_name' => null]);
        $this->move($event, 'start', 'finish');
        foreach (DB::table('event_prizes')->where('source', 'sponsor')->pluck('id') as $id) {
            $this->post_($this->head, "/event-prizes/{$id}/void", ['reason' => 'Tidak diundi.'])->assertOk();
        }
        $this->post_($this->head, "/event-prizes/{$bought}/void", ['reason' => 'Tidak diundi.'])->assertOk();
        $this->publish($this->draftReport($event)->json('data.id'))->assertOk();
    }

    public function test_a_report_waits_for_undecided_prizes_and_unrecorded_purchases(): void
    {
        [$event] = $this->attended(1);
        $this->fund($event, 1_000_000);
        $prize = $this->prizeId($event, ['source' => 'panitia', 'donor_name' => null]);
        $draw = $this->draw($prize)->assertCreated()->json('data.id');
        $this->move($event, 'finish');
        $report = $this->draftReport($event)->assertCreated()->json('data.id');
        $this->publish($report)->assertStatus(409)->assertJsonPath('code', 'report_has_pending_items');

        $this->post_($this->head, "/prize-draws/{$draw}/received")->assertOk();
        $this->publish($report)->assertStatus(409)->assertJsonPath('code', 'report_has_pending_items');

        $expense = $this->expense($event, $this->treasurer, 250_000, ['category' => 'hadiah', 'paid_on' => '2026-12-22', 'bank_reference' => 'TRF-H'])
            ->assertCreated()->json('data.id');
        $this->patch_($this->head, "/event-prizes/{$prize}", ['expense_id' => $expense])->assertOk();
        $this->publish($report)->assertOk()->assertJsonPath('data.content.prizes.0.name', 'Helm Contoh')
            ->assertJsonPath('data.content.prizes.0.source', 'panitia')
            ->assertJsonPath('data.content.summary.expense', 250_000);
    }

    public function test_cancelling_the_event_voids_open_prizes(): void
    {
        $event = $this->openEvent();
        $prize = $this->prizeId($event);
        $this->move($event, 'cancel');
        $this->assertDatabaseHas('event_prizes', ['id' => $prize, 'status' => 'gugur']);
    }

    public function test_names_are_masked_for_the_public_and_guest_winners_are_erased_after_retention(): void
    {
        [$event] = $this->attended(1);
        $prize = $this->prizeId($event);
        $draw = $this->draw($prize)->assertCreated()->json('data.id');
        $this->post_($this->head, "/prize-draws/{$draw}/received")->assertOk();
        $this->move($event, 'finish');
        $report = $this->draftReport($event)->json('data.id');
        $this->publish($report)->assertOk()->assertJsonPath('data.content.attendees.0', 'Tamu1 C. R.');

        $public = fn () => $this->guest('GET', "/events/{$event}/prizes")->assertOk()->json('data.0.winners.0.name');
        $this->assertSame('Tamu1 C. R.', $public());
        $this->assertStringNotContainsString('Rahasia', json_encode($this->guest('GET', "/event-reports/{$report}")->json()));
        // Laporan beku tidak menyimpan nama tamu pemenang.
        $this->assertStringNotContainsString('Tamu1', DB::table('org_reports')->value('snapshot'));

        $this->later(24 * 120);
        $this->artisan('events:purge-guest-data')->assertSuccessful();
        $this->assertSame('Peserta umum (data dihapus)', $public());
        foreach ([$this->head, $this->treasurer] as $insider) {
            $json = json_encode([
                $this->get_($insider, "/events/{$event}/draws")->json(),
                $this->get_($insider, "/event-reports/{$report}")->json(),
                $this->get_($insider, "/events/{$event}/prizes")->json(),
            ]);
            $this->assertStringNotContainsString('Tamu1', $json);
        }
        $this->assertSame(1, (int) DB::table('prize_draws')->value('eligible_count'));
    }
}
