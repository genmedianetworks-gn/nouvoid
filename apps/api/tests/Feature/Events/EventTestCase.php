<?php

namespace Tests\Feature\Events;

use App\Models\User;
use App\Modules\Organization\Models\Organization;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\CashTestCase;

abstract class EventTestCase extends CashTestCase
{
    private int $guest = 0;

    protected User $head;

    protected User $treasurer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->head = $this->officer($this->chapterA, 'ketua_chapter');
        $this->treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
    }

    protected function payload(array $data = []): array
    {
        return $data + [
            'type' => 'kopdar', 'title' => 'Kopdar Contoh', 'location' => 'Lapangan Contoh',
            'starts_at' => '2027-01-10T09:00:00+07:00', 'ends_at' => '2027-01-10T12:00:00+07:00',
        ];
    }

    protected function event(array $data = [], ?Organization $organization = null, ?User $by = null): int
    {
        $organization ??= $this->chapterA;

        return $this->post_($by ?? $this->head, "/organizations/{$organization->id}/events", $this->payload($data))
            ->assertCreated()->json('data.id');
    }

    protected function move(int $event, string ...$steps): void
    {
        foreach ($steps as $step) {
            $this->post_($this->head, "/events/{$event}/{$step}", $step === 'cancel' ? ['reason' => 'Hujan.'] : [])->assertOk();
        }
    }

    protected function running(array $data = []): int
    {
        $event = $this->event($data);
        $this->move($event, 'open', 'start');

        return $event;
    }

    /** Permintaan tanpa akun; tiap panggilan memakai alamat IP lain agar tidak terkena batas. */
    protected function guest(string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        app('auth')->forgetGuards();
        $this->guest++;

        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.'.intdiv($this->guest, 250).'.'.($this->guest % 250)])
            ->json($method, "/api/v1{$path}", $data, $headers);
    }

    protected function rsvp(int $event, string $phone = '081200000001', string $name = 'Budi Santoso Contoh', ?string $key = null): TestResponse
    {
        return $this->guest('POST', "/public/events/{$event}/registrations",
            ['name' => $name, 'phone' => $phone, 'consent' => true, 'form_ms' => 5000], ['Idempotency-Key' => $key ?? "rsvp-{$event}-{$this->guest}"]);
    }

    protected function checkIn(int $event, array $data, ?User $by = null): TestResponse
    {
        return $this->post_($by ?? $this->head, "/events/{$event}/check-ins", $data);
    }

    protected function appoint(int $event, string $role, ?Organization $home = null): User
    {
        $member = $this->member($home ?? $this->chapterA);
        $this->post_($this->head, "/events/{$event}/committee", ['member_number' => $member->member_number, 'role' => $role])
            ->assertCreated();

        return $member->user;
    }

    /** Kas event berisi subsidi dari kas umum. */
    protected function fund(int $event, int $amount = 1_000_000): int
    {
        $account = $this->post_($this->treasurer, "/events/{$event}/cash")->assertCreated()->json('data.id');
        if ($amount > 0) {
            $this->post_($this->treasurer, "/organizations/{$this->chapterA->id}/transfers", [
                'from_account_id' => $this->cash($this->chapterA)->id, 'to_account_id' => $account,
                'amount' => $amount, 'reason' => 'Subsidi internal event.',
            ])->assertCreated();
        }

        return $account;
    }

    protected function expense(int $event, User $by, int $amount, array $data = []): TestResponse
    {
        return $this->post_($by, "/events/{$event}/expenses", $data + [
            'category' => 'konsumsi', 'amount' => $amount, 'recipient_name' => 'Penyedia Contoh Jaya',
            'description' => 'Konsumsi peserta.', 'is_beneficiary' => false,
        ]);
    }

    protected function income(int $event, User $by, int $amount, array $data = [], ?string $key = null): TestResponse
    {
        return $this->post_($by, "/events/{$event}/incomes", $data + [
            'category' => 'donasi', 'amount' => $amount, 'received_on' => '2026-12-22',
            'donor_name' => 'Siti Aminah', 'description' => 'Donasi tunai.',
        ], $key);
    }

    protected function draftReport(int $event, array $data = [], ?User $by = null): TestResponse
    {
        return $this->post_($by ?? $this->treasurer, "/events/{$event}/reports", $data);
    }

    protected function publish(int $report, ?User $by = null): TestResponse
    {
        return $this->post_($by ?? $this->treasurer, "/reports/event/{$report}/publish");
    }
}
