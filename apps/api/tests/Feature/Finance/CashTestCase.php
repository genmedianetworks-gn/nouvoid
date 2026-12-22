<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/** Pengurus dan permintaan untuk uji buku kas, pengeluaran, dan pembalikan. */
abstract class CashTestCase extends FinanceTestCase
{
    protected int $openingBalance = 5_000_000;

    private int $key = 0;

    /**
     * Pengurus inti: ketua, bendahara, lalu anggota tanpa role.
     *
     * @return list<User>
     */
    protected function board(Organization $organization, int $size = 5): array
    {
        $level = $organization->type->value === 'nasional' ? 'pusat' : $organization->type->value;
        $users = [
            $this->officer($organization, "ketua_{$level}"),
            $this->officer($organization, "bendahara_{$level}"),
        ];
        while (count($users) < $size) {
            $users[] = $this->inti($organization);
        }

        return $users;
    }

    /** Pengurus inti tanpa izin apa pun; hak suaranya dari jabatan inti. */
    protected function inti(Organization $organization): User
    {
        $term = Term::query()->where('organization_id', $organization->id)->where('status', 'aktif')->first()
            ?? $this->term($organization);
        $member = $this->member($organization->type->value === 'chapter' ? $organization : $this->chapterA);
        $this->assign($this->position($organization, null), $term, $member);

        return $member->user;
    }

    protected function endAssignment(User $user): void
    {
        BoardAssignment::query()->where('member_profile_id', $user->memberProfile->id)->get()
            ->each->update(['status' => 'selesai', 'ends_on' => '2026-12-22']);
    }

    protected function cash(Organization $organization, string $type = 'umum'): FinancialAccount
    {
        return FinancialAccount::query()->where('organization_id', $organization->id)->where('type', $type)->sole();
    }

    protected function balance(Organization $organization, string $type = 'umum'): int
    {
        $account = $this->cash($organization, $type);
        $entries = $account->entries()->get();

        return $account->opening_balance
            + $entries->where('direction', 'masuk')->sum('amount')
            - $entries->where('direction', 'keluar')->sum('amount');
    }

    protected function post_(User $user, string $path, array $data = [], ?string $key = null): TestResponse
    {
        $this->actAs($user);
        $this->key++;

        return $this->postJson("/api/v1{$path}", $data, ['Idempotency-Key' => $key ?? "uji-{$this->key}"]);
    }

    protected function get_(User $user, string $path): TestResponse
    {
        $this->actAs($user);

        return $this->getJson("/api/v1{$path}");
    }

    protected function submit(User $user, Organization $organization, int $amount, array $data = [], ?string $key = null): TestResponse
    {
        return $this->post_($user, "/organizations/{$organization->id}/expenses", $data + [
            'account_id' => $this->cash($organization)->id, 'purpose' => 'operasional', 'category' => 'konsumsi',
            'amount' => $amount, 'recipient_name' => 'Penyedia Contoh', 'description' => 'Konsumsi rapat contoh.',
            'is_beneficiary' => false,
        ], $key);
    }

    protected function vote(User $user, int $expense, string $decision = 'setuju', ?string $reason = null): TestResponse
    {
        return $this->post_($user, "/expenses/{$expense}/votes", ['decision' => $decision, 'reason' => $reason]);
    }

    protected function payExpense(User $user, int $expense, array $data = []): TestResponse
    {
        return $this->post_($user, "/expenses/{$expense}/pay", $data);
    }

    protected function statusOf(string $table, int $id): string
    {
        return \DB::table($table)->where('id', $id)->value('status');
    }

    protected function later(int $hours): void
    {
        Carbon::setTestNow(now()->addHours($hours));
    }
}
