<?php

namespace App\Modules\Finance\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Finance\Models\CashIncome;
use App\Modules\Finance\Models\CashReceipt;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Finance\ProofStorage;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Foto nota pengeluaran dan bukti pemasukan: privat, dibaca lewat tautan sementara. */
class ReceiptController extends Controller
{
    public function __construct(
        private readonly FinanceAccess $access,
        private readonly EventAccess $events,
        private readonly ProofStorage $storage,
    ) {}

    public function expense(Request $request, Expense $expense): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->access->canViewRequest($user, $expense), 404);
        abort_unless($expense->submitter_user_id === $user->id || $this->access->canPay($user, $expense), 403);

        return $this->store($request, ['expense_id' => $expense->id], $expense->organization_id);
    }

    public function income(Request $request, CashIncome $income): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->seesIncome($user, $income), 404);
        abort_unless($income->created_by === $user->id
            || $this->access->canRecordCash($user, Organization::query()->findOrFail($income->organization_id)), 403);

        return $this->store($request, ['cash_income_id' => $income->id], $income->organization_id);
    }

    public function url(Request $request, CashReceipt $receipt): JsonResponse
    {
        $user = $request->user();
        abort_unless($receipt->expense_id !== null
            ? $this->access->canViewRequest($user, Expense::query()->findOrFail($receipt->expense_id))
            : $this->seesIncome($user, CashIncome::query()->findOrFail($receipt->cash_income_id)), 404);
        $expires = now()->addMinutes(RuleSetting::int('media.url_ttl_minutes'));

        return response()->json(['data' => [
            'url' => Storage::disk($receipt->disk)->temporaryUrl($receipt->path, $expires),
            'expires_at' => $expires->setTimezone('Asia/Jakarta')->toIso8601String(),
        ]]);
    }

    private function seesIncome(User $user, CashIncome $income): bool
    {
        $event = Event::query()->findOrFail(FinancialAccount::query()->findOrFail($income->financial_account_id)->event_id);

        return $this->events->canViewCash($user, $event);
    }

    private function store(Request $request, array $subject, int $organizationId): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'max:'.RuleSetting::int('payment_proof.max_kb')]]);
        $prepared = $this->storage->prepare($request->file('image'));
        // Kiriman ulang foto yang sama untuk catatan yang sama dijawab dengan bukti yang sudah ada.
        $existing = CashReceipt::query()->where($subject)->where('sha256', $prepared['sha256'])->first();
        if ($existing !== null) {
            return response()->json(['data' => ['id' => $existing->id]]);
        }
        $path = $this->storage->put($prepared, 'cash-receipts');

        try {
            $receipt = DB::transaction(function () use ($request, $subject, $organizationId, $prepared, $path) {
                $receipt = CashReceipt::query()->create($subject + [
                    'disk' => $this->storage->disk(), 'path' => $path, 'mime' => $prepared['mime'],
                    'bytes' => strlen($prepared['contents']), 'sha256' => $prepared['sha256'], 'uploaded_by' => $request->user()->id,
                ]);
                AuditLog::record($request->user(), 'receipt.uploaded', $receipt, $organizationId);

                return $receipt;
            });
        } catch (Throwable $e) {
            $this->storage->delete($path);
            throw $e;
        }

        return response()->json(['data' => ['id' => $receipt->id]], 201);
    }
}
