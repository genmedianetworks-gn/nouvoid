<?php

namespace Tests\Feature\Events;

use Illuminate\Support\Facades\DB;

class ReportTest extends EventTestCase
{
    private function finishedEvent(): array
    {
        $event = $this->event();
        $this->fund($event);
        $this->income($event, $this->treasurer, 200_000)->assertCreated();
        $this->expense($event, $this->treasurer, 300_000)->assertCreated();
        $this->move($event, 'open');
        $registration = $this->rsvp($event)->json('data.id');
        $this->rsvp($event, '081200000002', 'Rina Tidak Hadir');
        $this->move($event, 'start');
        $this->checkIn($event, ['registration_id' => $registration])->assertOk();

        return [$event, $registration];
    }

    public function test_a_report_shows_money_from_the_ledger_and_hides_names_from_the_public(): void
    {
        [$event] = $this->finishedEvent();
        $this->draftReport($event)->assertStatus(409)->assertJsonPath('code', 'report_not_allowed');
        $this->move($event, 'finish');
        $this->draftReport($event, [], $this->head)->assertForbidden();
        $report = $this->draftReport($event)->assertCreated()->json('data.id');
        $this->guest('GET', "/event-reports/{$report}")->assertNotFound();
        $this->guest('GET', '/event-reports')->assertJsonCount(0, 'data');
        $this->publish($report)->assertOk();

        $full = $this->get_($this->member()->user, "/event-reports/{$report}")->assertOk()->json('data');
        $this->assertTrue($full['full']);
        $this->assertEquals(['income' => 200_000, 'subsidy' => 1_000_000, 'expense' => 300_000, 'balance' => 900_000], $full['content']['summary']);
        $this->assertSame(['Budi S. C.'], $full['content']['attendees']);
        $this->assertFalse($full['content']['expenses'][0]['has_receipt']);
        $this->assertEquals(['registered' => 2, 'attended' => 1], $full['content']['attendance']);

        foreach ([null, $this->member($this->chapterB)->user] as $outsider) {
            $response = $outsider ? $this->get_($outsider, "/event-reports/{$report}") : $this->guest('GET', "/event-reports/{$report}");
            $data = $response->assertOk()->json('data');
            $this->assertFalse($data['full']);
            $json = json_encode($data);
            foreach (['Budi', 'Siti Aminah', 'Penyedia Contoh Jaya', '08120000', 'phone', 'attendees', 'description'] as $private) {
                $this->assertStringNotContainsString($private, $json);
            }
            $this->assertSame('P. C. J.', $data['content']['expenses'][0]['recipient_name']);
            $this->assertSame(1, $data['content']['attendance']['attended']);
        }
        $this->assertSame(0, DB::table('invoices')->count());
    }

    public function test_publishing_waits_for_unfinished_expenses(): void
    {
        $board = $this->board($this->national);
        [$chair, $treasurer] = $board;
        $event = $this->event(['type' => 'event_nasional'], $this->national, $chair);
        $this->post_($treasurer, "/events/{$event}/cash")->assertCreated();
        $this->income($event, $treasurer, 500_000)->assertCreated();
        $expense = $this->expense($event, $treasurer, 100_000)->assertCreated()->json('data.id');
        $this->post_($chair, "/events/{$event}/open")->assertOk();
        $this->post_($chair, "/events/{$event}/cancel", ['reason' => 'Batal.'])->assertOk();
        $report = $this->draftReport($event, [], $treasurer)->assertCreated()->json('data.id');

        $this->publish($report, $treasurer)->assertStatus(409)->assertJsonPath('code', 'report_has_pending_items');
        $this->post_($treasurer, "/expenses/{$expense}/cancel")->assertOk();
        $this->publish($report, $treasurer)->assertOk();
        // Event batal tetap terbaca batal.
        $this->assertSame('dibatalkan', $this->statusOf('events', $event));
    }

    public function test_published_reports_are_frozen_and_revisions_keep_history(): void
    {
        [$event] = $this->finishedEvent();
        $this->move($event, 'finish');
        $first = $this->draftReport($event)->json('data.id');
        $this->publish($first)->assertOk();
        $this->publish($first)->assertStatus(409)->assertJsonPath('code', 'report_published');
        $this->assertRejectedByDatabase('tidak bisa diubah', fn () => DB::table('org_reports')->where('id', $first)->update(['expense' => 1]));
        $this->assertRejectedByDatabase('tidak bisa diubah', fn () => DB::table('org_reports')->where('id', $first)->delete());

        $this->expense($event, $this->treasurer, 100_000)->assertCreated();
        $this->guest('GET', "/event-reports/{$first}")->assertJsonPath('data.changed_since_publish', true)
            ->assertJsonPath('data.content.summary.expense', 300_000);
        $this->draftReport($event)->assertStatus(422)->assertJsonPath('code', 'revision_reason_required');
        $second = $this->draftReport($event, ['revision_reason' => 'Tagihan vendor menyusul.'])->assertCreated()->json('data.id');
        $this->publish($second)->assertOk()->assertJsonPath('data.version', 2);

        $this->guest('GET', "/event-reports/{$first}")->assertJsonPath('data.superseded', true)->assertJsonPath('data.content.summary.expense', 300_000);
        $this->guest('GET', '/event-reports')->assertJsonCount(1, 'data')->assertJsonPath('data.0.summary.expense', 400_000);
        $this->guest('GET', "/events/{$event}/reports")->assertJsonCount(2, 'data');
        $this->assertSame('dilaporkan', $this->statusOf('events', $event));
    }
}
