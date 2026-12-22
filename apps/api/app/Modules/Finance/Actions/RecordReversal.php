<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class RecordReversal
{
    public function __construct(private readonly Ledger $ledger, private readonly ApprovalVoting $voting) {}

    public function handle(User $user, LedgerReversal $reversal): LedgerReversal
    {
        $this->voting->resolve($reversal);

        return DB::transaction(function () use ($user, $reversal) {
            $reversal = LedgerReversal::query()->lockForUpdate()->findOrFail($reversal->id);
            if ($reversal->status !== 'disetujui') {
                throw new DomainError('not_approved', 'Pembalikan ini tidak sedang menunggu dicatat.', 409);
            }

            return $this->record($user, $reversal);
        });
    }

    /** Panggil di dalam transaksi, dengan pembalikan berstatus disetujui. */
    public function record(User $user, LedgerReversal $reversal): LedgerReversal
    {
        $origin = $reversal->entry;
        $legs = $origin->kind === 'transfer'
            ? LedgerEntry::query()->where('transfer_id', $origin->transfer_id)->get()
            : collect([$origin]);
        $this->ledger->lock(...$legs->pluck('financial_account_id')->all());

        $before = $reversal->attributesToArray();
        $reversal->update(['status' => 'tercatat', 'recorded_by' => $user->id, 'recorded_at' => now()]);
        AuditLog::record($user, 'reversal.recorded', $reversal, $reversal->organization_id, $before);

        // Sisi yang mengeluarkan uang dulu, supaya saldo diperiksa sebelum sisi lainnya ditulis.
        foreach ($legs->sortByDesc(fn (LedgerEntry $leg) => $leg->direction === 'masuk') as $leg) {
            $this->ledger->post([
                'financial_account_id' => $leg->financial_account_id, 'entry_date' => EffectivePermissions::today(),
                'direction' => $leg->direction === 'masuk' ? 'keluar' : 'masuk', 'amount' => $reversal->amount,
                'kind' => 'pembalik', 'category' => $leg->category, 'description' => "Pembalikan entri #{$leg->id}",
                'reverses_entry_id' => $leg->id, 'reason' => $reversal->reason, 'restricted' => $leg->restricted,
            ], $user);
        }

        return $reversal;
    }
}
