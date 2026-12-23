<?php

namespace Tests\Feature\Events;

use Illuminate\Support\Facades\DB;

class EventTest extends EventTestCase
{
    public function test_a_free_event_runs_from_draft_to_reported_without_invoice_or_payment(): void
    {
        $before = [DB::table('invoices')->count(), DB::table('payments')->count()];
        $event = $this->event();
        $this->guest('GET', "/events/{$event}")->assertNotFound();
        $this->guest('GET', '/events')->assertOk()->assertJsonCount(0, 'data');

        $this->move($event, 'open');
        $this->rsvp($event)->assertCreated();
        $this->move($event, 'start', 'finish');
        $report = $this->draftReport($event)->assertCreated()->json('data.id');
        $this->assertSame('selesai', $this->statusOf('events', $event));
        $this->publish($report)->assertOk()->assertJsonPath('data.status', 'terbit');

        $this->assertSame('dilaporkan', $this->statusOf('events', $event));
        $this->assertSame($before, [DB::table('invoices')->count(), DB::table('payments')->count()]);
        $this->assertDatabaseCount('financial_accounts', 5);
        $this->guest('GET', '/events')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.mode', 'gratis');
    }

    public function test_only_the_organizer_head_creates_and_opens(): void
    {
        $other = $this->officer($this->chapterB, 'ketua_chapter');
        $path = "/organizations/{$this->chapterA->id}/events";
        $this->post_($other, $path, $this->payload())->assertForbidden();
        $this->post_($this->treasurer, $path, $this->payload())->assertForbidden();

        $event = $this->event();
        $this->post_($other, "/events/{$event}/open")->assertNotFound();
        $lead = $this->appoint($event, 'ketua_panitia');
        $this->post_($lead, "/events/{$event}/open")->assertForbidden();
        $this->move($event, 'open');
        $this->post_($lead, "/events/{$event}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->post_($lead, "/events/{$event}/start")->assertOk();
    }

    public function test_transitions_and_edits_follow_the_status(): void
    {
        $event = $this->event();
        $this->post_($this->head, "/events/{$event}/finish")->assertStatus(409)->assertJsonPath('code', 'invalid_transition');
        $this->move($event, 'open');
        $this->actAs($this->head);
        $this->patchJson("/api/v1/events/{$event}", ['title' => 'Judul baru'])->assertOk();
        $this->patchJson("/api/v1/events/{$event}", ['type' => 'touring'])->assertStatus(409)->assertJsonPath('code', 'event_locked');
        $this->move($event, 'start');
        $this->patchJson("/api/v1/events/{$event}", ['title' => 'Lagi'])->assertStatus(409);
    }

    public function test_schedule_type_and_quota_are_checked(): void
    {
        $path = "/organizations/{$this->chapterA->id}/events";
        $this->post_($this->head, $path, $this->payload(['ends_at' => '2027-01-10T08:00:00+07:00']))
            ->assertStatus(422)->assertJsonPath('code', 'invalid_schedule');
        $this->post_($this->head, $path, $this->payload(['type' => 'event_nasional']))
            ->assertStatus(422)->assertJsonPath('code', 'invalid_event_type');

        $event = $this->event(['quota' => 2]);
        $this->move($event, 'open');
        $this->rsvp($event, '081200000001')->assertCreated();
        $this->rsvp($event, '081200000002')->assertCreated();
        $this->actAs($this->head);
        $this->patchJson("/api/v1/events/{$event}", ['quota' => 1])->assertStatus(409)->assertJsonPath('code', 'quota_below_taken');
    }

    public function test_mode_and_organizer_cannot_change_in_the_database(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $this->rsvp($event)->assertCreated();
        // Sejak Stage 7A mode boleh berubah, tetapi hanya sebelum ada pendaftar.
        $this->assertRejectedByDatabase('mode', fn () => DB::table('events')->where('id', $event)->update(['mode' => 'berbayar']));
        $this->assertRejectedByDatabase('tidak bisa diubah', fn () => DB::table('events')->where('id', $event)->update(['organization_id' => $this->chapterB->id]));
        $this->assertRejectedByDatabase('laporan terbit', fn () => DB::table('events')->where('id', $event)->update(['status' => 'dilaporkan']));
    }

    public function test_an_arrears_organization_cannot_manage_events(): void
    {
        $this->chapterA->update(['status' => 'menunggak', 'status_reason' => 'Iuran lewat tenggat.']);
        $this->post_($this->head, "/organizations/{$this->chapterA->id}/events", $this->payload())->assertForbidden();
    }

    public function test_committee_is_limited_to_one_lead_and_one_treasurer(): void
    {
        $event = $this->event();
        $lead = $this->appoint($event, 'ketua_panitia');
        $second = $this->member($this->chapterA);
        $this->post_($this->head, "/events/{$event}/committee", ['member_number' => $second->member_number, 'role' => 'ketua_panitia'])
            ->assertStatus(409)->assertJsonPath('code', 'committee_role_taken');
        $this->post_($lead, "/events/{$event}/committee", ['member_number' => $second->member_number, 'role' => 'bendahara'])->assertForbidden();
        $this->post_($lead, "/events/{$event}/committee", ['member_number' => $second->member_number, 'role' => 'seksi', 'section_name' => 'Acara'])->assertCreated();
        $this->post_($this->head, "/events/{$event}/committee", ['member_number' => 'TIDAK-ADA', 'role' => 'seksi'])
            ->assertStatus(422)->assertJsonPath('code', 'not_active_member');
    }
}
