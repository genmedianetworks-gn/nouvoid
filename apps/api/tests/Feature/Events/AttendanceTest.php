<?php

namespace Tests\Feature\Events;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AttendanceTest extends EventTestCase
{
    public function test_guest_and_member_register_without_invoice(): void
    {
        $event = $this->event();
        $this->rsvp($event)->assertStatus(404);
        $this->move($event, 'open');
        $invoices = DB::table('invoices')->count();

        $guest = $this->rsvp($event)->assertCreated()->json('data');
        $member = $this->member();
        $this->post_($member->user, "/events/{$event}/registrations", ['consent' => true])->assertCreated();
        $this->get_($member->user, '/me/event-registrations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'terdaftar');

        $this->assertSame($invoices, DB::table('invoices')->count());
        $this->assertStringStartsWith("YNI-HADIR:{$event}:", $guest['qr']);
        $this->assertSame(2, DB::table('events')->where('id', $event)->value('seats_taken'));
        $row = DB::table('event_registrations')->where('id', $guest['id'])->first();
        $this->assertSame('0001', $row->phone_last4);
        // Disimpan utuh, tetapi tidak pernah keluar utuh lewat API atau audit.
        $this->assertSame('6281200000001', $row->phone);
        $list = $this->get_($this->head, "/events/{$event}/registrations")->assertOk()->getContent();
        $this->assertStringNotContainsString('81200000001', $list.json_encode($guest));
        $this->assertStringNotContainsString('81200000001', DB::table('audit_logs')->get()->toJson());
    }

    public function test_the_same_person_cannot_register_twice(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $this->rsvp($event, '081200000001')->assertCreated();
        $this->rsvp($event, '+62 812-0000-0001', 'Nama Lain')->assertStatus(409)->assertJsonPath('code', 'already_registered');

        $member = $this->member();
        $this->post_($member->user, "/events/{$event}/registrations", ['consent' => true])->assertCreated();
        $this->post_($member->user, "/events/{$event}/registrations", ['consent' => true])
            ->assertStatus(409)->assertJsonPath('code', 'already_registered');
    }

    public function test_resending_with_the_same_key_returns_the_same_registration(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $first = $this->rsvp($event, key: 'sama')->assertCreated()->json('data');
        $this->rsvp($event, key: 'sama')->assertOk()->assertJsonPath('data.id', $first['id']);
        $this->rsvp($event, '081200000009', key: 'sama')->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
    }

    public function test_quota_is_enforced_and_cancelling_frees_the_seat(): void
    {
        $event = $this->event(['quota' => 1]);
        $this->move($event, 'open');
        $first = $this->rsvp($event, '081200000001')->json('data');
        $this->rsvp($event, '081200000002')->assertStatus(409)->assertJsonPath('code', 'event_full');

        $path = "/public/event-registrations/{$first['id']}";
        $this->guest('GET', $path)->assertNotFound();
        $this->guest('DELETE', $path, [], ['X-Registration-Token' => 'salah'])->assertNotFound();
        // Isi QR tidak cukup untuk membatalkan.
        $this->guest('DELETE', $path, [], ['X-Registration-Token' => substr($first['qr'], -32)])->assertNotFound();
        $this->guest('DELETE', $path, [], ['X-Registration-Token' => $first['token']])->assertOk()->assertJsonPath('data.status', 'batal');
        $this->rsvp($event, '081200000001')->assertCreated();
    }

    public function test_check_in_needs_a_registration_and_counts_once(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $guest = $this->rsvp($event)->json('data');
        $this->checkIn($event, ['code' => $guest['qr']])->assertStatus(409)->assertJsonPath('code', 'not_checkinable');
        $this->move($event, 'start');
        $other = $this->running();

        $this->checkIn($event, ['code' => "YNI-HADIR:{$event}:999999.".str_repeat('a', 32)])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_checkin_code');
        $this->checkIn($other, ['code' => $guest['qr']])->assertStatus(422);
        $this->checkIn($other, ['registration_id' => $guest['id']])->assertStatus(422);

        $this->checkIn($event, ['code' => $guest['qr']])->assertOk()->assertJsonPath('data.already_checked_in', false)
            ->assertJsonPath('data.checkin_method', 'qr');
        $this->checkIn($event, ['code' => $guest['qr']])->assertOk()->assertJsonPath('data.already_checked_in', true);
        $this->get_($this->head, "/events/{$event}/registrations")->assertOk()->assertJsonPath('summary.attended', 1);
    }

    public function test_manual_check_in_is_recorded_as_manual_and_limited_to_committee(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $id = $this->rsvp($event)->json('data.id');
        $this->move($event, 'start');

        $this->checkIn($event, ['registration_id' => $id], $this->member()->user)->assertForbidden();
        $section = $this->appoint($event, 'seksi');
        $this->checkIn($event, ['registration_id' => $id], $section)->assertOk()->assertJsonPath('data.checkin_method', 'manual');
        $this->get_($section, "/events/{$event}/registrations?q=")->assertOk();
        $list = $this->get_($section, "/events/{$event}/registrations?q=0001")->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertArrayNotHasKey('phone', $list[0]);

        // Pencarian tidak boleh menembus ke peserta event lain.
        $other = $this->event();
        $this->move($other, 'open');
        $this->rsvp($other);
        $this->assertCount(1, $this->get_($section, "/events/{$event}/registrations?q=Budi")->assertOk()->json('data'));
        $this->assertCount(1, $this->get_($section, "/events/{$event}/registrations?q=0001")->assertOk()->json('data'));
    }

    public function test_cancelling_the_event_cancels_every_registration(): void
    {
        $event = $this->event(['quota' => 5]);
        $this->move($event, 'open');
        $this->rsvp($event, '081200000001');
        $id = $this->rsvp($event, '081200000002')->json('data.id');
        $this->move($event, 'start');
        $this->checkIn($event, ['registration_id' => $id])->assertOk();
        $this->move($event, 'cancel');

        $this->assertSame(['batal'], DB::table('event_registrations')->distinct()->pluck('status')->all());
        $this->assertNotNull(DB::table('event_registrations')->where('id', $id)->value('checked_in_at'));
        $this->assertSame(0, DB::table('events')->where('id', $event)->value('seats_taken'));
        $this->rsvp($event, '081200000003')->assertStatus(409)->assertJsonPath('code', 'event_not_open');
    }

    public function test_guest_data_is_removed_after_ninety_days(): void
    {
        $event = $this->event();
        $this->move($event, 'open');
        $id = $this->rsvp($event)->json('data.id');
        $this->move($event, 'start', 'finish');

        Carbon::setTestNow(now()->addDays(89));
        $this->artisan('events:purge-guest-data');
        $this->assertNotNull(DB::table('event_registrations')->where('id', $id)->value('guest_name'));
        Carbon::setTestNow(now()->addDay());
        $this->artisan('events:purge-guest-data');
        $row = DB::table('event_registrations')->where('id', $id)->first();
        $this->assertNull($row->guest_name);
        $this->assertNull($row->phone_hash);
        $this->assertNull($row->phone);
        $this->assertSame('Budi S. C.', $row->display_name);
    }
}
