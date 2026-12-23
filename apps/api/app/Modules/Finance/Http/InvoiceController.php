<?php

namespace App\Modules\Finance\Http;

use App\Http\Controllers\Controller;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    public function __construct(private readonly FinanceResource $resource) {}

    /** Tagihan atas nama saya, dan milik organisasi yang tagihannya saya bayar. */
    public function mine(Request $request, EffectivePermissions $permissions): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(InvoiceStatus::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $organizations = $permissions->ownOrganizationIds($user, Permission::PayOrgBills);
        $profile = $user->memberProfile?->id;

        $page = Invoice::query()
            ->where(fn ($q) => $q->whereIn('payer_organization_id', $organizations)
                // Tagihan sponsor mengikuti akun yang ditautkan sekarang, bukan saat tagihan terbit.
                ->orWhere(fn ($w) => $w->where('payer_user_id', $user->id)->where('purpose', '!=', InvoicePurpose::Sponsorship))
                ->orWhere(fn ($w) => $w->where('purpose', InvoicePurpose::Sponsorship)
                    ->whereIn('reference_id', Sponsorship::query()->where('sponsor_user_id', $user->id)->select('id')))
                ->when($profile, fn ($q) => $q->orWhere('payer_member_profile_id', $profile)))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(['organization', 'payerOrganization', 'payerMember', 'payerUser'])
            ->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Invoice $invoice) => $this->resource->invoice($invoice, $user)),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(Request $request, Invoice $invoice): JsonResponse
    {
        abort_unless(Gate::allows('view', $invoice), 404);

        return response()->json(['data' => $this->resource->detail($invoice, $request->user())]);
    }
}
