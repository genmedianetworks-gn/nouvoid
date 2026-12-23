<?php

namespace Tests\Feature\Membership;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Membership\Models\MemberRegistration;

/** Pengaman rilis: sebelum tanggal penagihan tidak ada tagihan dan tidak ada yang lolos gratis. */
class BillingGateTest extends RegistrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['ops.billing_opens_on' => '2027-02-01']);
        $this->travelTo('2027-01-31 23:59:00 Asia/Jakarta');
    }

    public function test_paid_and_free_member_registrations_are_refused_whole_before_the_date(): void
    {
        foreach ([$this->chapterA, $this->chapterB, null] as $chapter) {
            $this->applyMember($this->applicant(), $chapter)->assertStatus(409)
                ->assertJsonPath('code', 'billing_not_open')
                ->assertJsonPath('message', 'Penagihan dibuka tanggal 1 Februari 2027.');
        }

        $this->assertSame(0, MemberRegistration::query()->count());
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_registration_works_from_the_date_in_jakarta_time(): void
    {
        $this->travelTo('2027-02-01 00:00:00 Asia/Jakarta');

        $this->applyMember($this->applicant(), $this->chapterA)->assertCreated()->assertJsonPath('data.status', 'menunggu_bayar');
    }

    public function test_dues_are_not_generated_before_the_date(): void
    {
        $this->artisan('dues:generate')->expectsOutput('Penagihan dibuka tanggal 1 Februari 2027.')->assertSuccessful();
        $this->artisan('dues:evaluate')->expectsOutput('Penagihan dibuka tanggal 1 Februari 2027.')->assertSuccessful();

        $this->assertSame(0, Invoice::query()->count());
    }
}
