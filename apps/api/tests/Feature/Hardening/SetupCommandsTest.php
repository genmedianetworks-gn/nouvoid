<?php

namespace Tests\Feature\Hardening;

use App\Models\User;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Organization\Models\Organization;
use Tests\Feature\Governance\GovernanceTestCase;

/** K1: rekening, tarif, aturan, dan regional dari server, hanya atas nama admin sistem, tercatat. */
class SetupCommandsTest extends GovernanceTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create();
        SystemAdmin::query()->create(['user_id' => $this->admin->id, 'granted_at' => now()]);
    }

    public function test_every_command_refuses_someone_who_is_not_an_active_system_admin(): void
    {
        $other = User::factory()->create();
        foreach ([
            "ops:add-regional Baru --region=Utara --by={$other->email}",
            "ops:set-account {$this->chapterA->id} umum --by={$other->email}",
            "ops:set-tariff {$this->chapterA->id} registrasi_member 25000 --by={$other->email}",
            "ops:set-rule expense.min_approvals 4 --by={$other->email}",
        ] as $command) {
            $this->artisan($command)->assertFailed();
        }

        $this->assertSame(0, FinancialAccount::query()->count() + FeeSchedule::query()->count() + AuditLog::query()->count());
    }

    public function test_a_regional_account_tariff_and_rule_are_saved_with_an_audit_trail(): void
    {
        $by = "--by={$this->admin->email}";

        $this->artisan("ops:add-regional Utara --region=Utara {$by}")->assertSuccessful();
        $regional = Organization::query()->where('name', 'Utara')->firstOrFail();

        $this->artisan("ops:set-account {$this->chapterA->id} umum {$by}")
            ->expectsQuestion('Nama bank', 'Bank Contoh')
            ->expectsQuestion('Nomor rekening', '1234567890')
            ->expectsQuestion('Atas nama', 'Rekening Contoh')
            ->expectsQuestion('Saldo awal dalam rupiah (terkunci setelah disimpan)', '50000')
            ->assertSuccessful();
        $this->assertSame(50_000, FinancialAccount::query()->sole()->opening_balance);

        $this->artisan("ops:set-tariff {$this->chapterA->id} registrasi_member 25000 {$by}")->assertSuccessful();
        $this->assertSame(25_000, FeeSchedule::current($this->chapterA, InvoicePurpose::MemberRegistration)->amount);

        $this->travel(1)->days();
        $this->artisan("ops:set-rule expense.min_approvals 4 {$by}")->assertSuccessful();
        $this->assertSame(4, RuleSetting::int('expense.min_approvals'));

        $this->assertSame(
            ['account.created', 'fee_schedule.created', 'organization.created', 'rule_setting.created'],
            AuditLog::query()->pluck('action')->sort()->values()->all(),
        );
        $this->assertSame($this->admin->id, AuditLog::query()->pluck('actor_user_id')->unique()->sole());
        $this->assertStringNotContainsString('1234567890', AuditLog::query()->get()->toJson());
        $this->assertNotNull($regional);
    }

    public function test_bad_values_are_refused(): void
    {
        $by = "--by={$this->admin->email}";

        $this->artisan("ops:set-tariff {$this->chapterA->id} iuran_bulanan_regional 1000 {$by}")->assertFailed();
        $this->artisan("ops:set-tariff {$this->chapterA->id} registrasi_member 0 {$by}")->assertFailed();
        $this->artisan("ops:set-tariff {$this->chapterA->id} registrasi_member 1000 --from=2020-01-01 {$by}")->assertFailed();
        $this->artisan("ops:set-rule aturan.baru 1 {$by}")->assertFailed();
        $this->artisan("ops:set-rule expense.min_approvals '\"tiga\"' {$by}")->assertFailed();
    }
}
