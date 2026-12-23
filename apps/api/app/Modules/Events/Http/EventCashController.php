<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Finance\Actions\RecordIncome;
use App\Modules\Finance\Actions\SubmitExpense;
use App\Modules\Finance\Http\CashResource;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\CashIncome;
use App\Modules\Finance\Models\CashReceipt;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EventCashController extends Controller
{
    use ReadsIdempotencyKey;

    public function __construct(private readonly EventAccess $access, private readonly CashResource $cash) {}

    /** Kas event dibuat saat pertama dibutuhkan; rekeningnya disalin dari kas umum penyelenggara. */
    public function open(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->access->isOrgTreasurer($request->user(), $event));

        $account = DB::transaction(function () use ($request, $event) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->cash()->exists()) {
                throw new DomainError('event_cash_exists', 'Kas event ini sudah ada.', 409);
            }
            $general = FinancialAccount::query()->where('organization_id', $event->organization_id)
                ->where('type', 'umum')->where('status', 'aktif')->first()
                ?? throw new DomainError('account_not_set', 'Kas umum organisasi ini belum ada.');
            $account = FinancialAccount::query()->create([
                'organization_id' => $event->organization_id, 'organization_type' => $event->organization_type,
                'event_id' => $event->id, 'type' => 'event', 'name' => mb_substr("Kas event: {$event->title}", 0, 100),
                'bank_name' => $general->bank_name, 'account_number' => $general->account_number,
                'account_holder' => $general->account_holder,
            ]);
            AuditLog::record($request->user(), 'event.cash_opened', $account, $event->organization_id);

            return $account;
        });

        return response()->json(['data' => ['id' => $account->id, 'name' => $account->name]], 201);
    }

    public function show(Request $request, Event $event, Ledger $ledger): JsonResponse
    {
        $user = $request->user();
        $this->allow($request, $event, $this->access->canViewCash($user, $event));
        $account = $event->cash()->first();
        if ($account === null) {
            return response()->json(['data' => null]);
        }

        $entries = $account->entries()->orderByDesc('id')->get();
        $taken = $entries->pluck('reverses_entry_id')->filter()->merge(LedgerReversal::query()
            ->whereIn('ledger_entry_id', $entries->pluck('id'))->whereNotIn('status', ['ditolak', 'dibatalkan'])->pluck('ledger_entry_id'));
        $treasurer = $this->access->isOrgTreasurer($user, $event);

        return response()->json(['data' => [
            'account' => ['id' => $account->id, 'name' => $account->name],
            'balance' => $ledger->balance($account),
            'entries' => $entries->map(fn (LedgerEntry $entry) => $this->cash->entry($entry,
                $treasurer && $entry->kind !== 'pembalik' && ! $taken->contains($entry->id))),
        ]]);
    }

    public function incomes(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->access->canViewCash($request->user(), $event));
        $account = $event->cash()->first();
        $rows = $account ? CashIncome::query()->where('financial_account_id', $account->id)->orderByDesc('id')->get() : collect();

        return response()->json(['data' => $rows->map(fn (CashIncome $income) => $this->income($income))]);
    }

    public function recordIncome(Request $request, Event $event, RecordIncome $record): JsonResponse
    {
        $this->allow($request, $event, $this->access->canHandleCash($request->user(), $event));
        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', CashIncome::CATEGORIES)],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.EffectivePermissions::today()],
            'description' => ['required', 'string', 'max:500'],
            'donor_name' => ['nullable', 'string', 'max:100'],
            'bank_reference' => ['nullable', 'string', 'max:64'],
        ]);
        $data['amount'] = (int) $data['amount'];
        $income = $record->handle($request->user(), $this->account($event), $data, $this->idempotencyKey($request));

        return response()->json(['data' => $this->income($income)], $income->wasRecentlyCreated ? 201 : 200);
    }

    public function expenses(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $this->allow($request, $event, $this->access->canViewCash($user, $event) || $this->access->canSubmitExpense($user, $event));
        $account = $event->cash()->first();
        $all = $this->access->canViewCash($user, $event);
        $rows = $account ? Expense::query()->where('financial_account_id', $account->id)
            ->unless($all, fn ($q) => $q->where('submitter_user_id', $user->id))->orderByDesc('id')->get() : collect();

        return response()->json(['data' => $rows->map(fn (Expense $expense) => $this->expense($expense, $request))]);
    }

    /** Lewat jalur pengeluaran yang sama; kas dan tujuan ditetapkan server. */
    public function submitExpense(Request $request, Event $event, SubmitExpense $submit): JsonResponse
    {
        $this->allow($request, $event, $this->access->canSubmitExpense($request->user(), $event));
        $data = $request->validate([
            'category' => ['required', 'string', 'max:60'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'recipient_name' => ['required', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:1000'],
            'is_beneficiary' => ['required', 'boolean'],
            'paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.EffectivePermissions::today()],
            'bank_reference' => ['nullable', 'string', 'max:64'],
        ]);
        $data['amount'] = (int) $data['amount'];
        $data['is_beneficiary'] = (bool) $data['is_beneficiary'];

        $expense = $submit->handle($request->user(), $event->organization,
            $data + ['account_id' => $this->account($event)->id, 'purpose' => 'event'], $this->idempotencyKey($request));

        return response()->json(['data' => $this->expense($expense->refresh(), $request)], $expense->wasRecentlyCreated ? 201 : 200);
    }

    private function expense(Expense $expense, Request $request): array
    {
        return $this->cash->expense($expense, $request->user()) + [
            'receipts' => CashReceipt::query()->where('expense_id', $expense->id)->pluck('id'),
        ];
    }

    private function income(CashIncome $income): array
    {
        return [
            'id' => $income->id, 'category' => $income->category, 'amount' => $income->amount,
            'received_on' => $income->received_on->toDateString(), 'donor_name' => $income->donor_name,
            'description' => $income->description, 'bank_reference' => $income->bank_reference,
            'receipts' => CashReceipt::query()->where('cash_income_id', $income->id)->pluck('id'),
        ];
    }

    private function account(Event $event): FinancialAccount
    {
        return $event->cash()->first()
            ?? throw new DomainError('account_not_set', 'Kas event belum dibuat bendahara organisasi.');
    }

    private function allow(Request $request, Event $event, bool $allowed): void
    {
        abort_unless($this->access->canView($request->user(), $event), 404);
        abort_unless($allowed, 403);
    }
}
