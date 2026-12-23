<?php

namespace App\Modules\Finance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Actions\CancelRequest;
use App\Modules\Finance\ApprovalVoting;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\ExpenseApproval;
use App\Modules\Finance\Models\Votable;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Yang sama antara pengeluaran dan pembalikan: daftar, voting, berhalangan, batal. */
abstract class RequestController extends Controller
{
    use ReadsIdempotencyKey;

    public function __construct(
        protected readonly FinanceAccess $access,
        protected readonly ApprovalVoting $voting,
        protected readonly CashResource $resource,
    ) {}

    abstract protected function present(Votable $subject, Request $request): array;

    /** @param  class-string<Votable>  $model */
    protected function listFor(string $model, Request $request, Organization $organization): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->access->isOfficer($user, $organization), 404);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'status' => ['sometimes', 'string', 'max:16']]);
        $book = $this->access->canViewBook($user, $organization);

        $page = $model::query()->where('organization_id', $organization->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->unless($book, fn ($q) => $q->where(fn ($mine) => $mine->where('submitter_user_id', $user->id)
                ->orWhereHas('approvals', fn ($a) => $a->where('user_id', $user->id))))
            ->with($model === Expense::class ? ['organization', 'account', 'submitter', 'approvals.memberProfile'] : ['organization', 'entry', 'submitter', 'approvals.memberProfile'])
            ->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Votable $subject) => $this->present($subject, $request)),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    protected function visible(Votable $subject, Request $request): void
    {
        abort_unless($this->access->canViewRequest($request->user(), $subject), 404);
    }

    protected function respond(Votable $subject, Request $request, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->present($subject->refresh(), $request)], $status);
    }

    protected function castVote(Votable $subject, Request $request): JsonResponse
    {
        $this->visible($subject, $request);
        $data = $request->validate([
            'decision' => ['required', 'in:setuju,tolak'],
            'reason' => ['nullable', 'required_if:decision,tolak', 'string', 'max:500'],
        ]);

        return $this->respond($this->voting->vote($request->user(), $subject, $data['decision'], $data['reason'] ?? null), $request);
    }

    protected function excuseVoter(Votable $subject, ExpenseApproval $approval, Request $request): JsonResponse
    {
        $this->visible($subject, $request);
        abort_unless($subject->approvals()->whereKey($approval->id)->exists(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->respond($this->voting->excuse($request->user(), $subject, $approval, $data['reason']), $request);
    }

    protected function cancelRequest(Votable $subject, Request $request, CancelRequest $cancel): JsonResponse
    {
        $this->visible($subject, $request);

        return $this->respond($cancel->handle($request->user(), $subject), $request);
    }
}
