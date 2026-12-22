<?php

namespace App\Modules\Finance\Http;

use App\Modules\Finance\Actions\CancelRequest;
use App\Modules\Finance\Actions\RecordReversal;
use App\Modules\Finance\Actions\RequestReversal;
use App\Modules\Finance\Models\ExpenseApproval;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Finance\Models\LedgerReversal;
use App\Modules\Finance\Models\Votable;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReversalController extends RequestController
{
    protected function present(Votable $subject, Request $request): array
    {
        return $this->resource->reversal($subject, $request->user());
    }

    public function index(Request $request, Organization $organization): JsonResponse
    {
        return $this->listFor(LedgerReversal::class, $request, $organization);
    }

    public function store(Request $request, LedgerEntry $entry, RequestReversal $reverse): JsonResponse
    {
        $user = $request->user();
        $organization = Organization::query()->findOrFail($entry->organization_id);
        abort_unless($this->access->canViewBook($user, $organization), 404);
        abort_unless($this->access->canRecordCash($user, $organization), 403);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $reversal = $reverse->handle($user, $entry, (int) $data['amount'], $data['reason'], $this->idempotencyKey($request));

        return $this->respond($reversal, $request, $reversal->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, LedgerReversal $reversal): JsonResponse
    {
        $this->visible($reversal, $request);
        $this->voting->resolve($reversal);

        return $this->respond($reversal, $request);
    }

    public function vote(Request $request, LedgerReversal $reversal): JsonResponse
    {
        return $this->castVote($reversal, $request);
    }

    public function excuse(Request $request, LedgerReversal $reversal, ExpenseApproval $approval): JsonResponse
    {
        return $this->excuseVoter($reversal, $approval, $request);
    }

    public function cancel(Request $request, LedgerReversal $reversal, CancelRequest $cancel): JsonResponse
    {
        return $this->cancelRequest($reversal, $request, $cancel);
    }

    public function record(Request $request, LedgerReversal $reversal, RecordReversal $record): JsonResponse
    {
        $this->visible($reversal, $request);
        abort_unless($this->access->canRecordCash($request->user(), $reversal->organization), 403);

        return $this->respond($record->handle($request->user(), $reversal), $request);
    }
}
