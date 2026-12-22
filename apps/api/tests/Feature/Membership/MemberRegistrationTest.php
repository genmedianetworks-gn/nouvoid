<?php

namespace Tests\Feature\Membership;

use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Membership\Models\MemberProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MemberRegistrationTest extends RegistrationTestCase
{
    public function test_a_free_chapter_registration_is_approved_without_an_invoice(): void
    {
        $user = $this->applicant();
        $treasurer = $this->officer($this->chapterB, 'bendahara_chapter');

        $id = $this->applyMember($user, $this->chapterB)->assertCreated()
            ->assertJsonPath('data.status', 'diajukan')->assertJsonPath('data.invoice', null)->json('data.id');
        $this->assertNull($user->fresh()->memberProfile);

        $this->send($treasurer, "/member-registrations/{$id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'disetujui')->assertJsonPath('data.member_number', 'NVI-2026-000001');

        $profile = $user->fresh()->memberProfile;
        $this->assertSame('aktif', $profile->status->value);
        $this->assertSame($this->chapterB->id, $profile->activeMembership->organization_id);
        $this->assertNull($profile->activeMembership->paid_until);
        $this->assertSame(0, DB::table('invoices')->where('purpose', 'registrasi_member')->count());
        $this->fetch($user->fresh(), '/me/profile')->assertOk()->assertJsonPath('data.member_number', 'NVI-2026-000001');
    }

    public function test_a_paid_registration_is_not_valid_before_the_payment_is_verified(): void
    {
        $user = $this->applicant();
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $response = $this->applyMember($user, $this->chapterA)->assertCreated()
            ->assertJsonPath('data.status', 'menunggu_bayar')->assertJsonPath('data.invoice.amount', 25_000);
        [$id, $invoice] = [$response->json('data.id'), $response->json('data.invoice.id')];

        $this->send($treasurer, "/member-registrations/{$id}/approve")->assertStatus(409)->assertJsonPath('code', 'invoice_not_paid');
        $payment = $this->pay($user, Invoice::query()->findOrFail($invoice))->assertCreated()->json('data.id');
        $this->fetch($user, "/member-registrations/{$id}")->assertJsonPath('data.status', 'menunggu_verifikasi');
        $this->send($treasurer, "/member-registrations/{$id}/approve")->assertStatus(409);
        $this->send($treasurer, "/member-registrations/{$id}/reject", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('code', 'payment_in_progress');
        $this->assertNull($user->fresh()->memberProfile);

        $this->verify($treasurer, $payment)->assertOk();
        $this->assertSame(1, DB::table('ledger_entries')->where('payment_id', $payment)->where('amount', 25_000)->count());
        $this->send($treasurer, "/member-registrations/{$id}/reject", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('code', 'payment_in_progress');
        $this->send($user, "/member-registrations/{$id}/cancel")->assertStatus(409);
        $this->send($treasurer, "/member-registrations/{$id}/approve")->assertOk();
        $this->assertNotNull($user->fresh()->memberProfile);
    }

    public function test_a_second_approval_does_not_create_a_second_profile(): void
    {
        $user = $this->applicant();
        $head = $this->officer($this->chapterB, 'ketua_chapter');
        $id = $this->applyMember($user, $this->chapterB)->json('data.id');
        $profiles = MemberProfile::query()->count();

        $this->send($head, "/member-registrations/{$id}/approve")->assertOk();
        $this->send($head, "/member-registrations/{$id}/approve")->assertStatus(409)->assertJsonPath('code', 'registration_not_reviewable');

        $this->assertSame($profiles + 1, MemberProfile::query()->count());
        $this->assertSame(1, DB::table('org_members')->where('member_profile_id', $user->fresh()->memberProfile->id)->count());
        $this->applyMember($user->fresh(), $this->chapterB)->assertStatus(409)->assertJsonPath('code', 'already_member');
    }

    public function test_one_user_cannot_hold_two_open_registrations(): void
    {
        $user = $this->applicant();
        $this->applyMember($user, $this->chapterB)->assertCreated();

        $this->applyMember($user, $this->chapterA)->assertStatus(409)->assertJsonPath('code', 'registration_open');
        $this->applyChapter($user)->assertStatus(409)->assertJsonPath('code', 'registration_open');
        $this->assertSame(1, DB::table('member_registrations')->count());
    }

    public function test_a_resend_with_the_same_key_returns_the_same_registration(): void
    {
        $user = $this->applicant();
        $first = $this->applyMember($user, $this->chapterA, [], 'sama')->assertCreated()->json('data.id');

        $this->applyMember($user, $this->chapterA, [], 'sama')->assertOk()->assertJsonPath('data.id', $first);
        $this->applyMember($user, $this->chapterB, [], 'sama')->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
        $this->assertSame(1, DB::table('invoices')->count());
    }

    public function test_rejection_and_cancellation_create_no_profile_and_close_the_invoice(): void
    {
        $user = $this->applicant();
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $id = $this->applyMember($user, $this->chapterA)->json('data.id');

        $this->send($treasurer, "/member-registrations/{$id}/reject", [])->assertStatus(422);
        $this->send($treasurer, "/member-registrations/{$id}/reject", ['reason' => 'Data tidak cocok.'])->assertOk()
            ->assertJsonPath('data.status', 'ditolak')->assertJsonPath('data.rejection_reason', 'Data tidak cocok.');
        $this->assertNull($user->fresh()->memberProfile);
        $this->assertSame('batal', DB::table('invoices')->value('status'));

        $second = $this->applyMember($user, $this->chapterA)->assertCreated()->json('data.id');
        $this->send($user, "/member-registrations/{$second}/cancel")->assertOk()->assertJsonPath('data.status', 'dibatalkan');
        $this->assertSame(0, DB::table('invoices')->where('status', '!=', 'batal')->count());
        $this->assertNull($user->fresh()->memberProfile);
    }

    public function test_a_privater_is_always_billed_by_the_national_organization(): void
    {
        $user = $this->applicant();
        $response = $this->applyMember($user, null)->assertCreated()->assertJsonPath('data.invoice.amount', 15_000);
        $this->assertDatabaseHas('invoices', ['organization_id' => $this->national->id, 'payer_user_id' => $user->id, 'purpose' => 'registrasi_member']);
        $id = $response->json('data.id');
        $treasurer = $this->officer($this->national, 'bendahara_pusat');

        $this->settle($user, $response->json('data.invoice.id'), $treasurer);
        $this->send($treasurer, "/member-registrations/{$id}/approve")->assertOk();

        $profile = $user->fresh()->memberProfile;
        $this->assertSame('privater', $profile->type->value);
        $this->assertSame($this->national->id, $profile->activeMembership->organization_id);
        $this->assertSame(0, DB::table('org_members')->where('member_profile_id', $profile->id)->where('organization_type', 'chapter')->count());
        $this->assertSame('2027-01-21', $profile->activeMembership->paid_until->toDateString());
        $this->fetch($user->fresh(), '/me/profile')->assertJsonPath('data.paid_until', '2027-01-21');
        $this->fetch($user->fresh(), '/me/permissions')->assertJsonCount(0, 'data');
        $this->applyChapter($user->fresh())->assertStatus(422)->assertJsonPath('code', 'not_eligible_head');
    }

    public function test_a_privater_without_a_national_tariff_cannot_register(): void
    {
        DB::statement('alter table fee_schedules disable trigger user');
        DB::table('fee_schedules')->where('organization_id', $this->national->id)->where('purpose', 'registrasi_member')->delete();
        DB::statement('alter table fee_schedules enable trigger user');

        $this->applyMember($this->applicant(), null)->assertStatus(422)->assertJsonPath('code', 'fee_not_set');
        $this->assertSame(0, DB::table('member_registrations')->count());
    }

    public function test_privater_periods_multiply_the_tariff_and_only_listed_periods_are_accepted(): void
    {
        foreach ([3 => 45_000, 6 => 90_000, 12 => 180_000] as $periods => $amount) {
            $this->applyMember($this->applicant(), null, ['periods' => $periods])->assertCreated()->assertJsonPath('data.invoice.amount', $amount);
        }
        $this->applyMember($this->applicant(), null, ['periods' => 2])->assertStatus(422);
        $this->applyMember($this->applicant(), $this->chapterB, ['periods' => 1])->assertStatus(422);
    }

    public function test_a_yearly_privater_tariff_allows_one_period_only(): void
    {
        $this->tariff($this->national, InvoicePurpose::MemberRegistration, 150_000, ['effective_from' => '2026-06-01']);

        $this->applyMember($this->applicant(), null, ['periods' => 3])->assertStatus(422)->assertJsonPath('code', 'invalid_periods');
        $this->applyMember($this->applicant(), null)->assertCreated()->assertJsonPath('data.invoice.amount', 150_000);
    }

    public function test_paid_until_stays_at_the_end_of_a_short_month(): void
    {
        Carbon::setTestNow('2027-01-31 10:00:00 Asia/Jakarta');
        $user = $this->applicant();
        $treasurer = $this->officer($this->national, 'bendahara_pusat');
        $response = $this->applyMember($user, null)->assertCreated();
        $this->settle($user, $response->json('data.invoice.id'), $treasurer);
        $this->send($treasurer, "/member-registrations/{$response->json('data.id')}/approve")->assertOk();

        $this->assertSame('2027-02-28', $user->fresh()->memberProfile->activeMembership->paid_until->toDateString());
    }

    public function test_a_tariff_change_leaves_an_issued_invoice_alone(): void
    {
        $user = $this->applicant();
        $id = $this->applyMember($user, $this->chapterA)->json('data.id');
        $this->tariff($this->chapterA, InvoicePurpose::MemberRegistration, 99_000, ['effective_from' => '2026-06-01']);

        $this->fetch($user, "/member-registrations/{$id}")->assertJsonPath('data.invoice.amount', 25_000);
    }

    public function test_only_the_destination_chapter_treasurer_or_head_may_see_and_decide(): void
    {
        $user = $this->applicant();
        $id = $this->applyMember($user, $this->chapterA)->json('data.id');
        $other = $this->officer($this->chapterB, 'bendahara_chapter');

        $this->fetch($other, "/member-registrations/{$id}")->assertNotFound();
        $this->send($other, "/member-registrations/{$id}/approve")->assertNotFound();
        $this->send($other, "/member-registrations/{$id}/reject", ['reason' => 'x'])->assertNotFound();
        $this->fetch($other, "/organizations/{$this->chapterA->id}/member-registrations")->assertForbidden();
        $this->fetch($this->applicant(), "/member-registrations/{$id}")->assertNotFound();

        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $this->fetch($head, "/organizations/{$this->chapterA->id}/member-registrations")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_an_officer_cannot_decide_their_own_registration(): void
    {
        $head = $this->officer($this->chapterB, 'ketua_chapter');
        $id = $this->applyMember($this->applicant(), $this->chapterB)->json('data.id');
        DB::table('member_registrations')->where('id', $id)->update(['user_id' => $head->id]);

        $this->send($head, "/member-registrations/{$id}/approve")->assertForbidden()->assertJsonPath('code', 'self_review');
    }

    public function test_an_officer_whose_term_ended_loses_the_right_to_decide(): void
    {
        $head = $this->officer($this->chapterB, 'ketua_chapter');
        $id = $this->applyMember($this->applicant(), $this->chapterB)->json('data.id');

        Carbon::setTestNow('2029-01-02 10:00:00 Asia/Jakarta');

        $this->send($head, "/member-registrations/{$id}/approve")->assertNotFound();
    }

    public function test_the_adart_acceptance_is_recorded_with_its_version(): void
    {
        $user = $this->applicant();
        $this->applyMember($user, $this->chapterB, ['adart_version' => '0'])->assertStatus(409)->assertJsonPath('code', 'adart_version_outdated');
        $this->applyMember($user, $this->chapterB, ['adart_accepted' => false])->assertStatus(422);

        $id = $this->applyMember($user, $this->chapterB)->json('data.id');

        $this->assertDatabaseHas('document_acceptances', [
            'user_id' => $user->id, 'document' => 'ad_art', 'version' => '1', 'context' => 'registrasi_member', 'reference_id' => $id,
        ]);
        $this->assertRejectedByDatabase('hanya bertambah', fn () => DB::table('document_acceptances')->delete());
        $this->fetch($user, '/membership/registration-options')->assertOk()->assertJsonPath('data.adart_version', '1')
            ->assertJsonPath('data.privater.amount', 15_000)->assertJsonPath('data.privater.periods', [1, 3, 6, 12]);
    }

    public function test_the_database_keeps_one_open_registration_and_forbids_deletes(): void
    {
        $user = $this->applicant();
        $this->applyMember($user, $this->chapterB)->assertCreated();
        $row = (array) DB::table('member_registrations')->first();
        unset($row['id']);

        $this->assertRejectedByDatabase('member_registrations_one_open_per_user',
            fn () => DB::table('member_registrations')->insert(['idempotency_key' => 'lain'] + $row));
        $this->assertRejectedByDatabase('tidak boleh dihapus', fn () => DB::table('member_registrations')->delete());
    }

    public function test_member_list_is_for_the_chapter_head_treasurer_and_national_head(): void
    {
        $this->member($this->chapterB);
        $path = "/organizations/{$this->chapterB->id}/members";

        foreach ([[$this->chapterB, 'ketua_chapter'], [$this->chapterB, 'bendahara_chapter'], [$this->national, 'ketua_pusat']] as [$organization, $role]) {
            $this->fetch($this->officer($organization, $role), $path)->assertOk()
                ->assertJsonStructure(['data' => [['full_name', 'member_number', 'city', 'joined_at', 'status']]])
                ->assertJsonMissingPath('data.0.email')->assertJsonMissingPath('data.0.user_id');
        }
        foreach ([[$this->chapterA, 'ketua_chapter'], [$this->west, 'ketua_regional'], [$this->national, 'bendahara_pusat']] as [$organization, $role]) {
            $this->fetch($this->officer($organization, $role), $path)->assertForbidden();
        }
        $this->fetch($this->applicant(), $path)->assertForbidden();
    }
}
