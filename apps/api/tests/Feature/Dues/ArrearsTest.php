<?php

namespace Tests\Feature\Dues;

use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\LedgerEntry;

class ArrearsTest extends DuesTestCase
{
    public function test_a_chapter_in_arrears_loses_features_and_vote_but_can_still_pay_and_recovers(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $this->generate('chapter');
        $invoice = $this->subscription($this->chapterA)->invoice_id;
        $this->assertTrue($this->hasVote($this->chapterA));
        $this->fetch($head, "/organizations/{$this->chapterA->id}/members")->assertOk();

        $this->at('2027-02-01 00:30:00');
        $this->assertSame(3, $this->evaluate());

        $this->assertSame('menunggak', $this->chapterA->fresh()->status->value);
        $this->assertFalse($this->hasVote($this->chapterA));
        $this->fetch($head, "/organizations/{$this->chapterA->id}/members")->assertForbidden();
        $this->fetch($head, "/organizations/{$this->chapterA->id}/accounts")->assertNotFound();
        $status = $this->fetch($head, "/organizations/{$this->chapterA->id}/status")->assertOk()
            ->assertJsonPath('data.status', 'menunggak')->assertJsonPath('data.has_voting_right', false)
            ->assertJsonPath('data.overdue.0.period', '2027');
        $this->assertStringContainsString('2027 belum dibayar', $status->json('data.status_reason'));
        $this->assertStringNotContainsString('100', $status->getContent());
        // Publik tidak diberi tahu ada tunggakan.
        $this->getJson("/api/v1/organizations/{$this->chapterA->id}")->assertJsonPath('data.status', 'aktif');

        // Tagihan tetap bisa dilihat dan dibayar.
        $this->fetch($head, '/me/dues')->assertOk()->assertJsonPath('data.0.id', $invoice)->assertJsonPath('data.0.can_pay', true);
        $payment = $this->upload($head, $invoice);
        $this->assertSame('menunggak', $this->chapterA->fresh()->status->value);
        $this->verify($treasurer, $payment)->assertOk();

        $this->assertSame('aktif', $this->chapterA->fresh()->status->value);
        $this->assertNull($this->chapterA->fresh()->status_reason);
        $this->assertSame('lunas', $this->subscription($this->chapterA)->status);
        $this->assertTrue($this->hasVote($this->chapterA));
        $this->fetch($head, "/organizations/{$this->chapterA->id}/members")->assertOk();

        // Satu payment, satu entri kas lewat jalur Stage 2, dan tetap terbatas.
        $entry = LedgerEntry::query()->where('payment_id', $payment)->sole();
        $this->assertTrue($entry->restricted);
        $this->assertSame(100_000, $entry->amount);
        $this->verify($treasurer, $payment)->assertConflict();
        $this->assertSame(1, LedgerEntry::query()->where('payment_id', $payment)->count());
    }

    public function test_proof_uploaded_on_time_and_verified_late_keeps_the_vote(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $this->generate('chapter');

        $this->at('2027-01-31 23:59:59');
        $payment = $this->upload($head, $this->subscription($this->chapterA)->invoice_id);

        $this->at('2027-06-01 10:00:00');
        $this->evaluate();
        $this->assertSame('aktif', $this->chapterA->fresh()->status->value);
        $this->assertSame('belum_bayar', $this->subscription($this->chapterA)->status);
        $this->assertTrue($this->hasVote($this->chapterA));

        $this->verify($treasurer, $payment)->assertOk();
        $this->assertTrue($this->hasVote($this->chapterA));
    }

    public function test_proof_uploaded_one_second_late_does_not_count(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $this->generate('chapter');

        $this->at('2027-02-01 00:00:00');
        // Tanggal transfer yang diisi pembayar tidak dipakai.
        $this->upload($head, $this->subscription($this->chapterA)->invoice_id);
        $this->assertFalse($this->hasVote($this->chapterA));
        $this->evaluate();
        $this->assertSame('menunggak', $this->chapterA->fresh()->status->value);
    }

    public function test_a_rejected_on_time_proof_gets_three_days_once(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $this->generate('chapter');
        $invoice = $this->subscription($this->chapterA)->invoice_id;
        $this->at('2027-01-30 10:00:00');
        $first = $this->upload($head, $invoice);
        $this->at('2027-02-10 10:00:00');
        $this->reject($treasurer, $first)->assertOk();
        $this->assertTrue($this->hasVote($this->chapterA));

        $this->at('2027-02-13 23:00:00');
        $second = $this->upload($head, $invoice);
        $this->at('2027-03-01 10:00:00');
        $this->evaluate();
        $this->assertTrue($this->hasVote($this->chapterA));

        // Unggahan ulang yang ditolak lagi tidak membuka masa baru.
        $this->reject($treasurer, $second)->assertOk();
        $this->assertFalse($this->hasVote($this->chapterA));
        $this->assertSame('menunggak', $this->chapterA->fresh()->status->value);
    }

    public function test_payment_does_not_lift_a_restriction_from_another_cause(): void
    {
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $this->generate('chapter');
        $this->chapterA->update(['status' => 'ditangguhkan', 'status_reason' => 'Berkas belum lengkap']);
        $this->at('2027-02-01 00:30:00');
        $this->evaluate();
        $this->settle($head, $this->subscription($this->chapterA)->invoice_id, $treasurer);

        $this->assertSame('ditangguhkan', $this->chapterA->fresh()->status->value);
        $this->assertSame('Berkas belum lengkap', $this->chapterA->fresh()->status_reason);
    }

    public function test_a_regional_in_arrears_is_restricted_then_suspended_and_recovers(): void
    {
        $chair = $this->officer($this->west, 'ketua_regional');
        $treasurer = $this->officer($this->west, 'bendahara_regional');
        $central = $this->officer($this->national, 'bendahara_pusat');
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $this->generate('chapter');
        $this->generate('regional');

        $this->at('2027-01-01 00:30:00');
        $this->generate('regional');
        $this->evaluate();
        $this->assertSame('menunggak', $this->west->fresh()->status->value);
        $this->fetch($chair, "/organizations/{$this->west->id}/accounts")->assertNotFound();
        $this->send($chair, "/organizations/{$this->west->id}/units", ['name' => 'Divisi', 'function' => 'acara'])->assertForbidden();
        $this->fetch($chair, "/organizations/{$this->west->id}/status")->assertOk()->assertJsonPath('data.overdue.0.period', '2026-12');
        // Pembayaran chapter di wilayahnya tetap bisa diverifikasi.
        $this->settle($head, $this->subscription($this->chapterA)->invoice_id, $treasurer);

        foreach (['2027-02-01', '2027-03-01'] as $date) {
            $this->at("{$date} 00:30:00");
            $this->generate('regional');
            $this->evaluate();
        }
        $this->at('2027-03-21 00:30:00');
        $this->evaluate();
        $this->assertSame('ditangguhkan', $this->west->fresh()->status->value);
        $this->assertStringContainsString('2026-12', $this->west->fresh()->status_reason);
        $this->fetch($chair, '/me/dues')->assertOk();

        foreach (['2026-12', '2027-01', '2027-02', '2027-03'] as $month) {
            $this->settle($chair, $this->regionalDue($this->west, $month)->invoice_id, $central);
        }
        $this->assertSame('aktif', $this->west->fresh()->status->value);
        $this->assertNull($this->west->fresh()->status_reason);
        $this->assertSame(4, LedgerEntry::query()->where('organization_id', $this->national->id)->where('restricted', false)->count());
    }

    public function test_an_unpaid_renewal_never_touches_the_vote_and_only_locks_when_the_chapter_says_so(): void
    {
        $member = $this->member($this->chapterA);
        $head = $this->officer($this->chapterA, 'ketua_chapter');
        $this->at('2027-01-05 09:00:00');
        $this->generate('member');
        $this->at('2027-03-01 09:00:00');
        $this->evaluate();

        $mine = MembershipRenewal::query()->where('member_profile_id', $member->id)->sole();
        $this->assertSame('kedaluwarsa', $mine->status);
        $this->assertTrue($this->hasVote($this->chapterA));
        $this->assertSame('aktif', $this->chapterA->fresh()->status->value);
        // "catat": tidak ada yang dikunci.
        $this->send($member->user, '/me/motorcycles', ['variant' => 'Nouvo Z', 'year' => 2010, 'color' => 'Biru'])->assertCreated();

        $this->tariff($this->chapterA, InvoicePurpose::Renewal, 50_000, [
            'is_mandatory' => true, 'arrears_effect' => 'kunci_fitur', 'effective_from' => '2027-03-01',
        ]);
        $this->at('2028-01-05 09:00:00');
        $this->generate('member');
        $this->at('2028-03-01 09:00:00');
        $this->evaluate();
        $this->send($member->user, '/me/motorcycles', ['variant' => 'Nouvo Z', 'year' => 2010, 'color' => 'Biru'])
            ->assertForbidden()->assertJsonPath('code', 'membership_suspended');
        $this->fetch($member->user, '/me/membership')->assertJsonPath('data.features_locked', true);
        // Status anggota tidak diubah, jadi jabatan ketua tidak ikut gugur oleh iurannya sendiri.
        $this->assertSame('aktif', $head->memberProfile->fresh()->status->value);
        $this->fetch($head, "/organizations/{$this->chapterA->id}/members")->assertOk();

        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $locked = MembershipRenewal::query()->where('member_profile_id', $member->id)->where('period_year', 2028)->sole();
        $this->settle($member->user, $locked->invoice_id, $treasurer);
        $this->send($member->user, '/me/motorcycles', ['variant' => 'Nouvo Z', 'year' => 2011, 'color' => 'Biru'])->assertCreated();
    }
}
