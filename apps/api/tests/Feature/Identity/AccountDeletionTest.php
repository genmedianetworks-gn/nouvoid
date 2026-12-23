<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Identity\Mail\AccountMail;
use App\Modules\Membership\Models\MemberRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Membership\RegistrationTestCase;

class AccountDeletionTest extends RegistrationTestCase
{
    private const PASSWORD = 'rahasia-uji-123';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function person(): User
    {
        return User::factory()->create(['password' => self::PASSWORD]);
    }

    private function request(User $user): void
    {
        $this->actAs($user);
        $this->postJson('/api/v1/me/deletion/code', ['password' => self::PASSWORD])->assertNoContent();
        $code = Mail::queued(AccountMail::class, fn (AccountMail $m) => $m->purpose === 'hapus')->last()->code;
        $this->postJson('/api/v1/me/deletion', ['password' => self::PASSWORD, 'code' => $code])->assertNoContent();
    }

    public function test_it_needs_the_password_and_the_emailed_code(): void
    {
        $user = $this->person();
        $this->actAs($user);

        $this->postJson('/api/v1/me/deletion/code', ['password' => 'salah'])->assertStatus(422);
        $this->postJson('/api/v1/me/deletion', ['password' => self::PASSWORD, 'code' => '000000'])->assertStatus(422);
        $this->assertNull($user->refresh()->deletion_scheduled_for);
    }

    public function test_while_waiting_the_account_can_read_and_cancel_but_not_create(): void
    {
        $user = $this->person();
        $this->request($user);
        // Di aplikasi nyata akun dibaca ulang tiap permintaan.
        $this->actAs($user->refresh());

        $this->getJson('/api/v1/me')->assertOk();
        $this->applyMember($user, $this->chapterA)->assertStatus(409)->assertJsonPath('code', 'account_pending_deletion');
        $this->actAs($user);
        $this->deleteJson('/api/v1/me/deletion')->assertNoContent();
        $user->refresh();
        $this->applyMember($user, $this->chapterA)->assertCreated();
    }

    public function test_after_fourteen_days_personal_data_is_removed_and_unpaid_bills_are_cancelled(): void
    {
        $user = $this->person();
        $email = $user->email;
        $this->applyMember($user, $this->chapterA)->assertCreated();
        $this->request($user);

        $this->travel(13)->days();
        $this->artisan('accounts:delete-due')->expectsOutput('0 akun dihapus.');
        $this->travel(2)->days();
        $this->artisan('accounts:delete-due')->expectsOutput('1 akun dihapus.');

        $user->refresh();
        $this->assertSame('Akun dihapus', $user->name);
        $this->assertNull($user->password);
        $this->assertNull(User::findByEmail($email));
        $this->assertSame('batal', Invoice::query()->sole()->status->value);
        $registration = MemberRegistration::query()->sole();
        $this->assertSame(['dibatalkan', 'Akun dihapus'], [$registration->status, $registration->full_name]);
    }

    public function test_an_active_officer_is_blocked_both_when_asking_and_on_the_day(): void
    {
        $officer = $this->officer($this->chapterA, 'ketua_chapter');
        $officer->forceFill(['password' => self::PASSWORD])->save();
        $this->actAs($officer);
        $this->getJson('/api/v1/me/deletion')->assertOk()->assertJsonCount(1, 'data.blockers');

        $later = $this->person();
        $this->request($later);
        SystemAdmin::query()->create(['user_id' => $later->id, 'granted_at' => now()]);
        $this->travel(15)->days();

        $this->artisan('accounts:delete-due')->expectsOutput('0 akun dihapus.');
        $this->assertNull($later->refresh()->deleted_at);
    }

    public function test_paid_money_records_stay_untouched(): void
    {
        $user = $this->person();
        $invoice = $this->applyMember($user, $this->chapterA)->assertCreated()->json('data.invoice_id')
            ?? MemberRegistration::query()->sole()->invoice_id;
        $treasurer = $this->officer($this->chapterA, 'bendahara_chapter');
        $this->settle($user, $invoice, $treasurer);
        $before = DB::table('ledger_entries')->get()->toJson();

        // Sudah dibayar tetapi belum diputuskan: ditahan dulu.
        $this->actAs($user->refresh());
        $this->getJson('/api/v1/me/deletion')->assertJsonCount(1, 'data.blockers');
        $chair = $this->officer($this->chapterA, 'ketua_chapter');
        $this->actAs($chair);
        $this->postJson('/api/v1/member-registrations/'.MemberRegistration::query()->sole()->id.'/approve')->assertOk();

        $this->request($user->refresh());
        $this->travel(15)->days();
        $this->artisan('accounts:delete-due')->expectsOutput('1 akun dihapus.');

        $this->assertSame($before, DB::table('ledger_entries')->get()->toJson());
        $this->assertSame('lunas', Invoice::query()->sole()->status->value);
    }
}
