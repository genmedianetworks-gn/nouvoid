<?php

namespace Tests\Feature\Events;

use App\Models\User;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Finance\Models\Invoice;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/** Event chapter A: head = ketua chapter (menyetujui), treasurer = bendahara (mencatat dan memverifikasi). */
abstract class PaidTestCase extends EventTestCase
{
    private int $shade = 100;

    protected User $regionalHead;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.documents_disk' => 'local']);
        $this->regionalHead = $this->officer($this->west, 'ketua_regional');
    }

    protected function tearDown(): void
    {
        foreach (['perjanjian-sponsor', 'imbal-balik', 'sponsor-barang', 'bukti-publik'] as $folder) {
            Storage::disk('local')->deleteDirectory($folder);
        }
        parent::tearDown();
    }

    protected function image(): UploadedFile
    {
        return $this->proof($this->shade++);
    }

    protected function upload(User $by, string $path, array $data): TestResponse
    {
        $this->actAs($by);

        return $this->post("/api/v1{$path}", $data, ['Accept' => 'application/json']);
    }

    /** Event chapter yang sudah dibuka, berkas kasnya ada dan kosong. */
    protected function openEvent(array $data = []): int
    {
        $event = $this->event($data);
        $this->move($event, 'open');
        $this->fund($event, 0);

        return $event;
    }

    protected function tier(int $event, array $data = [], ?User $by = null): int
    {
        return $this->post_($by ?? $this->head, "/events/{$event}/sponsorship-tiers", $data + [
            'name' => 'Utama', 'min_amount' => 500_000, 'benefits' => ['Spanduk di lokasi', 'Disebut saat acara'], 'quota' => 2,
        ])->assertCreated()->json('data.id');
    }

    protected function record(int $event, int $tier, array $data = [], ?User $by = null): TestResponse
    {
        return $this->post_($by ?? $this->treasurer, "/events/{$event}/sponsorships", $data + [
            'tier_id' => $tier, 'kind' => 'dana', 'committed_amount' => 500_000, 'sponsor_name' => 'PT Contoh Sejahtera',
        ]);
    }

    /** Dicatat, disepakati ketua, lalu ditagih. @return array{0: int, 1: Invoice} */
    protected function billed(int $event, int $tier, array $data = []): array
    {
        $id = $this->record($event, $tier, $data)->assertCreated()->json('data.id');
        $this->post_($this->head, "/sponsorships/{$id}/agree")->assertOk();
        $invoice = $this->post_($this->treasurer, "/sponsorships/{$id}/invoice")->assertCreated()->json('data.id');

        return [$id, Invoice::query()->findOrFail($invoice)];
    }

    protected function approvedPaidEvent(array $data = []): int
    {
        $event = $this->event($data);
        $request = $this->post_($this->head, "/events/{$event}/paid-requests", [
            'reason' => 'Biaya lokasi.', 'ticket_plan' => 'Satu jenis tiket Rp50.000.',
        ])->assertCreated()->json('data.id');
        $this->post_($this->regionalHead, "/paid-requests/{$request}/approve")->assertOk();
        $this->move($event, 'open');
        $this->fund($event, 0);

        return $event;
    }

    protected function ticketType(int $event, array $data = [], bool $open = true, ?User $by = null): int
    {
        $type = $this->post_($by ?? $this->head, "/events/{$event}/ticket-types", $data + [
            'name' => 'Umum', 'price' => 50_000, 'quota' => 10, 'payment_hours' => 24,
            'sales_start_at' => '2026-12-01T00:00:00+07:00', 'sales_end_at' => '2027-01-09T23:00:00+07:00',
        ])->assertCreated()->json('data.id');
        if ($open) {
            $this->post_($by ?? $this->head, "/ticket-types/{$type}/open")->assertOk();
        }

        return $type;
    }

    protected function buyer(): User
    {
        return User::factory()->create();
    }

    protected function buy(User $user, int $event, int $type, ?string $key = null, array $data = []): TestResponse
    {
        return $this->post_($user, "/events/{$event}/tickets", $data + [
            'ticket_type_id' => $type, 'attendee_name' => 'Budi Santoso Contoh', 'accept_refund_policy' => true,
        ], $key);
    }

    /** Beli, unggah bukti, dan verifikasi bendahara. */
    protected function paidTicket(User $user, int $event, int $type): EventRegistration
    {
        $id = $this->buy($user, $event, $type)->assertCreated()->json('data.id');
        $ticket = EventRegistration::query()->findOrFail($id);
        $payment = $this->pay($user, $ticket->invoice, [], $this->image())->assertCreated()->json('data.id');
        $this->verify($this->treasurer, $payment)->assertOk();

        return $ticket->refresh();
    }

    protected function eventBalance(int $event): int
    {
        return $this->get_($this->treasurer, "/events/{$event}/cash")->assertOk()->json('data.balance');
    }
}
