<?php

namespace App\Modules\Finance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Actions\RejectPayment;
use App\Modules\Finance\Actions\SubmitPayment;
use App\Modules\Finance\Actions\VerifyPayment;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\InvoiceAccess;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class PaymentController extends Controller
{
    public function __construct(private readonly FinanceResource $resource) {}

    public function store(SubmitPaymentRequest $request, Invoice $invoice, SubmitPayment $submit): JsonResponse
    {
        $data = $request->validated();
        $data['amount'] = (int) $data['amount'];
        $payment = $submit->handle($request->user(), $invoice, $request->file('proof'), $data);

        return $this->respond($request, $payment, $payment->wasRecentlyCreated ? 201 : 200);
    }

    /** Antrean hanya berisi organisasi tempat user memegang izin verifikasi hari ini. */
    public function pending(Request $request, EffectivePermissions $permissions, InvoiceAccess $access): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $user = $request->user();
        $organizations = $permissions->ownOrganizationIds($user, Permission::VerifyPayments);

        // Bukti pesanan, tiket, dan sponsor hanya untuk yang memang boleh memeriksanya.
        $hidden = Payment::query()->where('status', PaymentStatus::Pending)
            ->whereHas('invoice', fn ($q) => $q->whereIn('organization_id', $organizations)->whereIn('purpose', [InvoicePurpose::Order, InvoicePurpose::Sponsorship, InvoicePurpose::Ticket]))
            ->with('invoice.organization', 'invoice.payerUser')->get()
            ->reject(fn (Payment $payment) => $access->isVerifier($user, $payment->invoice))->pluck('id');

        $page = Payment::query()->where('status', PaymentStatus::Pending)->whereNotIn('id', $hidden)
            ->whereHas('invoice', fn ($q) => $q->whereIn('organization_id', $organizations))
            ->with(['invoice.organization', 'invoice.payerOrganization', 'invoice.payerMember', 'invoice.payerUser', 'invoice.pendingPayments'])
            ->orderBy('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Payment $payment) => $this->resource->payment($payment, $user) + [
                'invoice' => $this->resource->invoice($payment->invoice, $user),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** Tautan sementara; hanya diberikan setelah policy lolos. */
    public function proofUrl(Payment $payment): JsonResponse
    {
        abort_unless(Gate::allows('view', $payment), 404);

        $expires = now()->addMinutes(RuleSetting::int('payment_proof.url_ttl_minutes'));
        $url = Storage::disk($payment->proof->disk)->temporaryUrl($payment->proof->path, $expires);

        return response()->json(['data' => ['url' => $url, 'expires_at' => $expires->setTimezone('Asia/Jakarta')->toIso8601String()]]);
    }

    public function verify(Request $request, Payment $payment, VerifyPayment $verify): JsonResponse
    {
        $this->authorizeVerify($payment);
        $data = $request->validate(['bank_reference' => ['nullable', 'string', 'max:64']]);

        return $this->respond($request, $verify->handle($request->user(), $payment, $data['bank_reference'] ?? null));
    }

    public function reject(Request $request, Payment $payment, RejectPayment $reject): JsonResponse
    {
        $this->authorizeVerify($payment);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->respond($request, $reject->handle($request->user(), $payment, $data['reason']));
    }

    private function authorizeVerify(Payment $payment): void
    {
        abort_unless(Gate::allows('view', $payment), 404);
        Gate::authorize('verify', $payment);
    }

    private function respond(Request $request, Payment $payment, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->resource->payment($payment->load('invoice'), $request->user())], $status);
    }
}
