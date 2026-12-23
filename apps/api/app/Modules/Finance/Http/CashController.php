<?php

namespace App\Modules\Finance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Actions\TransferCash;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Http\GovernanceResource;
use App\Modules\Governance\InterimRights;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashController extends Controller
{
    use ReadsIdempotencyKey;

    public function __construct(private readonly FinanceAccess $access, private readonly Ledger $ledger) {}

    /** Organisasi tempat user punya urusan kas hari ini. */
    public function mine(Request $request, EffectivePermissions $permissions): JsonResponse
    {
        $user = $request->user();
        $organizations = $permissions->officerGrants($user)->map(fn (array $grant) => $grant['assignment']->organization)
            ->merge(app(InterimRights::class)->grants($user)->map(fn (array $grant) => $grant['organization']))
            ->unique('id')->values();

        return response()->json(['data' => $organizations
            ->filter(fn (Organization $o) => $this->access->isOfficer($user, $o) || $this->access->canViewBook($user, $o))
            ->map(fn (Organization $o) => [
                'organization' => GovernanceResource::organization($o),
                'can_view_book' => $this->access->canViewBook($user, $o),
                'can_record_cash' => $this->access->canRecordCash($user, $o),
                'can_submit' => $this->access->canSubmit($user, $o),
            ])->values()]);
    }

    /** Pengaju yang bukan pengurus inti melihat nama kas untuk mengisi formulir, tanpa saldo. */
    public function accounts(Request $request, Organization $organization): JsonResponse
    {
        $user = $request->user();
        $book = $this->access->canViewBook($user, $organization);
        abort_unless($book || $this->access->canSubmit($user, $organization), 404);

        return response()->json(['data' => FinancialAccount::query()->where('organization_id', $organization->id)->orderBy('id')->get()
            ->map(fn (FinancialAccount $account) => [
                'id' => $account->id, 'name' => $account->name, 'type' => $account->type, 'status' => $account->status,
            ] + ($book ? ['balance' => $this->ledger->balance($account)] : []))]);
    }

    public function ledger(Request $request, FinancialAccount $account): JsonResponse
    {
        $user = $request->user();
        $organization = Organization::query()->findOrFail($account->organization_id);
        abort_unless($this->access->canViewBook($user, $organization), 404);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        $page = LedgerEntry::query()->where('financial_account_id', $account->id)->orderByDesc('id')->paginate(50);
        $records = $this->access->canRecordCash($user, $organization);
        $ids = collect($page->items())->pluck('id');
        $taken = LedgerEntry::query()->whereIn('reverses_entry_id', $ids)->pluck('reverses_entry_id')
            ->merge(LedgerReversal::query()->whereIn('ledger_entry_id', $ids)->whereNotIn('status', ['ditolak', 'dibatalkan'])->pluck('ledger_entry_id'));
        $resource = app(CashResource::class);

        return response()->json([
            'data' => collect($page->items())->map(fn (LedgerEntry $entry) => $resource->entry($entry,
                $records && in_array($entry->kind, ['pengeluaran', 'transfer', 'pemasukan'], true) && ! $taken->contains($entry->id))),
            'summary' => $this->ledger->summary([$organization->id], $account->id) + ['opening_balance' => $account->opening_balance],
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function transfer(Request $request, Organization $organization, TransferCash $transfer): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->access->canViewBook($user, $organization), 404);
        abort_unless($this->access->canRecordCash($user, $organization), 403);
        $data = $request->validate([
            'from_account_id' => ['required', 'integer'],
            'to_account_id' => ['required', 'integer', 'different:from_account_id'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $row = $transfer->handle($user, $organization, (int) $data['from_account_id'], (int) $data['to_account_id'],
            (int) $data['amount'], $data['reason'], $this->idempotencyKey($request));

        return response()->json(['data' => $row->only(['id', 'from_account_id', 'to_account_id', 'amount', 'reason'])], $row->wasRecentlyCreated ? 201 : 200);
    }
}
