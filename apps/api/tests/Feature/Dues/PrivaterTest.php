<?php

namespace Tests\Feature\Dues;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\LedgerEntry;
use PHPUnit\Framework\Attributes\DataProvider;

class PrivaterTest extends DuesTestCase
{
    public static function periods(): array
    {
        return [[1, '2027-02-15'], [3, '2027-04-15'], [6, '2027-07-15'], [12, '2028-01-15']];
    }

    #[DataProvider('periods')]
    public function test_several_periods_are_one_bill_one_proof_one_ledger_entry(int $periods, string $until): void
    {
        $member = $this->privater();
        $treasurer = $this->officer($this->national, 'bendahara_pusat');
        $invoice = $this->renew($member, $periods)->assertCreated()->assertJsonPath('data.invoice.amount', 15_000 * $periods)->json('data.invoice.id');
        $this->assertSame(1, Invoice::query()->where('payer_member_profile_id', $member->id)->count());
        $this->assertSame('2027-01-15', $this->paidUntil($member));

        $payment = $this->upload($member->user, $invoice);
        $this->verify($treasurer, $payment)->assertOk();

        $this->assertSame($until, $this->paidUntil($member));
        $this->assertSame(15_000 * $periods, LedgerEntry::query()->where('payment_id', $payment)->sole()->amount);
    }

    public function test_replay_change_of_choice_and_invalid_requests(): void
    {
        $member = $this->privater();
        $first = $this->renew($member, 3, 'sama')->assertCreated()->json('data.invoice.id');
        $this->renew($member, 3, 'sama')->assertOk()->assertJsonPath('data.invoice.id', $first);
        $this->renew($member, 6, 'sama')->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $this->renew($member, 3)->assertOk()->assertJsonPath('data.invoice.id', $first);

        $second = $this->renew($member, 6)->assertCreated()->json('data.invoice.id');
        $this->assertSame('batal', Invoice::query()->find($first)->status->value);

        $this->upload($member->user, $second);
        $this->renew($member, 12)->assertConflict()->assertJsonPath('code', 'payment_in_progress');
        $this->renew($member, 2)->assertUnprocessable();
        $this->renew($this->member($this->chapterA), 1)->assertUnprocessable()->assertJsonPath('code', 'not_privater');
        $this->send($member->user, '/me/privater-renewals', ['periods' => 1], '')->assertUnprocessable();
    }

    public function test_a_late_privater_is_suspended_keeps_billing_access_and_is_restored(): void
    {
        $member = $this->privater();
        $treasurer = $this->officer($this->national, 'bendahara_pusat');

        $this->at('2027-01-22 23:59:59');
        $this->evaluate();
        $this->assertSame('aktif', $member->fresh()->status->value);

        $this->at('2027-03-10 09:00:00');
        $this->evaluate();
        $this->assertSame('ditangguhkan', $member->fresh()->status->value);
        $this->send($member->user, '/me/motorcycles', ['variant' => 'Nouvo Z', 'year' => 2010, 'color' => 'Biru'])
            ->assertForbidden()->assertJsonPath('code', 'membership_suspended');
        $this->fetch($member->user, '/me/membership')->assertOk()->assertJsonPath('data.features_locked', true)
            ->assertJsonPath('data.options.0.amount', 15_000);

        $invoice = $this->renew($member, 1)->assertCreated()->json('data.invoice.id');
        $this->fetch($member->user, '/me/dues')->assertJsonPath('data.0.id', $invoice);
        $this->fetch($member->user, "/invoices/{$invoice}")->assertOk();
        $payment = $this->upload($member->user, $invoice);
        $this->assertSame('ditangguhkan', $member->fresh()->status->value);

        $this->at('2027-03-12 09:00:00');
        $this->verify($treasurer, $payment)->assertOk();
        // Tanpa tagih mundur: dihitung dari tanggal unggah.
        $this->assertSame('2027-04-09', $this->paidUntil($member));
        $this->assertSame('aktif', $member->fresh()->status->value);
        $this->send($member->user, '/me/motorcycles', ['variant' => 'Nouvo Z', 'year' => 2010, 'color' => 'Biru'])->assertCreated();
    }

    public function test_proof_within_the_grace_period_continues_the_old_period_even_if_verified_late(): void
    {
        $member = $this->privater();
        $treasurer = $this->officer($this->national, 'bendahara_pusat');
        $this->at('2027-01-22 23:59:59');
        $payment = $this->upload($member->user, $this->renew($member, 3)->json('data.invoice.id'));

        $this->at('2027-02-20 09:00:00');
        $this->evaluate();
        $this->assertSame('aktif', $member->fresh()->status->value);
        $this->verify($treasurer, $payment)->assertOk();
        $this->assertSame('2027-04-15', $this->paidUntil($member));
    }

    public function test_month_end_periods_stop_at_the_last_day(): void
    {
        $member = $this->privater('2027-01-30');
        $treasurer = $this->officer($this->national, 'bendahara_pusat');
        $this->settle($member->user, $this->renew($member, 1)->json('data.invoice.id'), $treasurer);
        $this->assertSame('2027-02-28', $this->paidUntil($member));
    }
}
