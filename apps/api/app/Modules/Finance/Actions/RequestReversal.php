<?php

namespace App\Modules\Finance\Actions;

use App\Models\User;
use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class RequestReversal
{
    use Idempotent;

    public function __construct(private readonly ApprovalVoting $voting, private readonly RecordReversal $record) {}

    public function handle(User $user, LedgerEntry $entry, int $amount, string $reason, string $key): LedgerReversal
    {
        return DB::transaction(function () use ($user, $entry, $amount, $reason, $key) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($entry->organization_id);
            $fingerprint = $this->fingerprint(['entry' => $entry->id, 'amount' => $amount, 'reason' => $reason]);
            $existing = LedgerReversal::query()->where('submitter_user_id', $user->id)->where('idempotency_key', $key)->first();
            if ($this->replay($existing, $fingerprint)) {
                return $existing;
            }

            $this->assertReversible($entry, $amount);
            $direct = $organization->type === OrganizationType::Chapter;
            $reversal = LedgerReversal::query()->create([
                'organization_id' => $organization->id, 'ledger_entry_id' => $entry->id, 'amount' => $amount,
                'reason' => $reason, 'submitter_user_id' => $user->id,
                'status' => $direct ? 'disetujui' : 'diajukan',
                'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ] + ($direct ? [] : $this->voting->terms($amount)));
            AuditLog::record($user, 'ledger.reversal_requested', $reversal, $organization->id);

            if ($direct) {
                return $this->record->record($user, $reversal);
            }
            $this->voting->freeze($reversal);

            return $reversal;
        });
    }

    private function assertReversible(LedgerEntry $entry, int $amount): void
    {
        if ($entry->kind === 'pembayaran') {
            throw new DomainError('payment_not_reversible', 'Entri dari pembayaran tagihan belum bisa dibalik.');
        }
        if ($entry->kind === 'pembalik') {
            throw new DomainError('not_reversible', 'Entri pembalik tidak bisa dibalik.');
        }
        if ($amount > $entry->amount) {
            throw new DomainError('reversal_too_large', 'Jumlah melebihi entri asal.');
        }

        // Transfer selalu dibalik utuh, dan sekali untuk kedua sisinya.
        $ids = [$entry->id];
        if ($entry->kind === 'transfer') {
            if ($amount !== $entry->amount) {
                throw new DomainError('transfer_reversal_in_full', 'Transfer hanya bisa dibalik penuh.');
            }
            $ids = LedgerEntry::query()->where('transfer_id', $entry->transfer_id)->pluck('id')->all();
        }

        $taken = LedgerReversal::query()->whereIn('ledger_entry_id', $ids)->whereNotIn('status', ['ditolak', 'dibatalkan'])->exists()
            || LedgerEntry::query()->whereIn('reverses_entry_id', $ids)->exists();
        if ($taken) {
            throw new DomainError('already_reversed', 'Entri ini sudah dibalik atau sedang diajukan.', 409);
        }
    }
}
