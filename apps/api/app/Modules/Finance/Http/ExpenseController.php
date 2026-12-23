<?php

namespace App\Modules\Finance\Http;

use App\Modules\Finance\Actions\CancelRequest;
use App\Modules\Finance\Actions\PayExpense;
use App\Modules\Finance\Actions\SubmitExpense;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\ExpenseApproval;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Finance\Models\Votable;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends RequestController
{
    protected function present(Votable $subject, Request $request): array
    {
        return $this->resource->expense($subject, $request->user());
    }

    public function index(Request $request, Organization $organization): JsonResponse
    {
        return $this->listFor(Expense::class, $request, $organization);
    }

    public function store(Request $request, Organization $organization, SubmitExpense $submit): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->access->isOfficer($user, $organization), 404);
        abort_unless($this->access->canSubmit($user, $organization), 403);
        $data = $request->validate([
            'account_id' => ['required', 'integer'],
            'purpose' => ['required', 'in:operasional,event,produksi_merchandise'],
            'category' => ['required', 'string', 'max:60'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'recipient_name' => ['required', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:1000'],
            'is_beneficiary' => ['required', 'boolean'],
            ...$this->paymentRules(),
        ]);
        $data['amount'] = (int) $data['amount'];
        $data['is_beneficiary'] = (bool) $data['is_beneficiary'];

        $expense = $submit->handle($user, $organization, $data, $this->idempotencyKey($request));

        return $this->respond($expense, $request, $expense->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, Expense $expense): JsonResponse
    {
        $this->visible($expense, $request);
        $this->voting->resolve($expense);

        return $this->respond($expense, $request);
    }

    public function vote(Request $request, Expense $expense): JsonResponse
    {
        return $this->castVote($expense, $request);
    }

    public function excuse(Request $request, Expense $expense, ExpenseApproval $approval): JsonResponse
    {
        return $this->excuseVoter($expense, $approval, $request);
    }

    public function cancel(Request $request, Expense $expense, CancelRequest $cancel): JsonResponse
    {
        return $this->cancelRequest($expense, $request, $cancel);
    }

    public function pay(Request $request, Expense $expense, PayExpense $pay): JsonResponse
    {
        $this->visible($expense, $request);
        abort_unless($this->access->canPay($request->user(), $expense), 403);
        $data = $request->validate($this->paymentRules());

        return $this->respond($pay->handle($request->user(), $expense, $data['paid_on'] ?? null, $data['bank_reference'] ?? null), $request);
    }

    /** Pengeluaran dan pembalikan yang menunggu suara user ini. */
    public function queue(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $waiting = fn (string $model) => $model::query()->where('status', 'diajukan')
            ->where(fn ($q) => $q->where('requires_unanimous', true)->orWhere('voting_deadline_at', '>', now()))
            ->whereHas('approvals', fn ($q) => $q->where('user_id', $user->id)->whereNull('decision')->whereNull('excused_at'));

        // Halaman disusun dari nomor saja; hanya isi halaman ini yang dimuat lengkap.
        $page = $waiting(Expense::class)->toBase()->selectRaw("'expense' as kind, id")
            ->unionAll($waiting(LedgerReversal::class)->toBase()->selectRaw("'reversal' as kind, id"))
            ->orderBy('kind')->orderBy('id')->paginate(20);
        $ids = collect($page->items())->groupBy('kind')->map(fn ($rows) => $rows->pluck('id'));
        $expenses = Expense::query()->with(['organization', 'account', 'submitter', 'approvals.memberProfile'])->findMany($ids->get('expense', []))->keyBy('id');
        $reversals = LedgerReversal::query()->with(['organization', 'entry', 'submitter', 'approvals.memberProfile'])->findMany($ids->get('reversal', []))->keyBy('id');

        $items = collect($page->items())->map(fn (object $row) => ['kind' => $row->kind] + ($row->kind === 'expense'
            ? $this->resource->expense($expenses[$row->id], $user)
            : $this->resource->reversal($reversals[$row->id], $user)))
            ->filter(fn (array $item) => $item['can_vote'])->values();

        return response()->json([
            'data' => $items,
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    private function paymentRules(): array
    {
        return [
            'paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.EffectivePermissions::today()],
            'bank_reference' => ['nullable', 'string', 'max:64'],
        ];
    }
}
