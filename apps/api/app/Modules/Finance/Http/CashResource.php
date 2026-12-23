<?php

namespace App\Modules\Finance\Http;

use App\Models\User;
use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\ExpenseApproval;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Finance\Models\Votable;
use App\Modules\Governance\Http\GovernanceResource;
use Carbon\CarbonInterface;

/** Bentuk jawaban buku kas. Tombol yang boleh ditekan dihitung server, bukan client. */
class CashResource
{
    public function __construct(private readonly FinanceAccess $access, private readonly ApprovalVoting $voting) {}

    public function entry(LedgerEntry $entry, bool $canReverse): array
    {
        return [
            'id' => $entry->id,
            'entry_date' => $entry->entry_date->toDateString(),
            'direction' => $entry->direction,
            'amount' => $entry->amount,
            'kind' => $entry->kind,
            'category' => $entry->category,
            'description' => $entry->description,
            'reason' => $entry->reason,
            'reverses_entry_id' => $entry->reverses_entry_id,
            'can_reverse' => $canReverse,
        ];
    }

    public function expense(Expense $expense, User $user): array
    {
        return $this->request($expense, $user) + [
            'account' => ['id' => $expense->account->id, 'name' => $expense->account->name],
            'purpose' => $expense->purpose,
            'category' => $expense->category,
            'recipient_name' => $expense->recipient_name,
            'description' => $expense->description,
            'submitter_is_beneficiary' => $expense->submitter_is_beneficiary,
            'paid_at' => $this->time($expense->paid_at),
            'can_pay' => $expense->status === 'disetujui' && $this->access->canPay($user, $expense)
                && ! ($expense->submitter_is_beneficiary && $expense->submitter_user_id === $user->id),
        ];
    }

    public function reversal(LedgerReversal $reversal, User $user): array
    {
        return $this->request($reversal, $user) + [
            'reason' => $reversal->reason,
            'entry' => $this->entry($reversal->entry, false),
            'recorded_at' => $this->time($reversal->recorded_at),
            'can_record' => $reversal->status === 'disetujui' && $this->access->canRecordCash($user, $reversal->organization),
        ];
    }

    private function request(Votable $request, User $user): array
    {
        $direct = $request->voting_deadline_at === null;
        $lapsed = $direct ? collect() : $this->voting->lapsed($request);
        // Daftar memuatnya sekaligus; jalur lain membaca ulang.
        $approvals = $request->relationLoaded('approvals') ? $request->approvals : $request->approvals()->with('memberProfile')->get();
        $mine = $approvals->firstWhere('user_id', $user->id);
        $open = $request->status === 'diajukan'
            && ($request->requires_unanimous || now()->lessThan($request->voting_deadline_at));
        $officer = $this->access->isOfficer($user, $request->organization);
        $head = $this->access->isHead($user, $request->organization);

        return [
            'id' => $request->id,
            'organization' => GovernanceResource::organization($request->organization),
            'amount' => $request->amount,
            'status' => $request->status,
            'submitter_name' => $request->submitter->name,
            'requires_unanimous' => $request->requires_unanimous,
            'voting_deadline_at' => $this->time($request->voting_deadline_at),
            'awaiting_extra' => $request->status === 'diajukan' && $request->requires_unanimous
                && now()->greaterThanOrEqualTo($request->voting_deadline_at),
            'rejection_reason' => $request->rejection_reason,
            'submitted_at' => $this->time($request->created_at),
            'tally' => $direct ? null : $this->voting->tally($request) + ['minimum' => $request->min_approvals],
            'approvals' => $approvals->map(fn (ExpenseApproval $a) => [
                'id' => $a->id,
                'name' => $a->memberProfile->full_name,
                'decision' => $a->decision,
                'source' => $a->source,
                'reason' => $a->reason,
                'excused_reason' => $a->excused_reason,
                'lapsed' => $lapsed->contains($a->id),
                'can_excuse' => $open && $request->requires_unanimous && $head && $a->user_id !== $user->id
                    && $a->decision === null && $a->excused_at === null,
            ])->all(),
            'can_vote' => $open && $officer && $mine !== null && $mine->decision === null
                && $mine->excused_at === null && ! $lapsed->contains($mine->id),
            'can_cancel' => in_array($request->status, ['diajukan', 'disetujui'], true)
                && $request->submitter_user_id === $user->id,
        ];
    }

    private function time(?CarbonInterface $value): ?string
    {
        return $value?->setTimezone('Asia/Jakarta')->toIso8601String();
    }
}
