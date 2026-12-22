<?php

namespace App\Modules\Finance\Dues\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Dues\Actions\RenewPrivater;
use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Dues\Models\PrivaterRenewal;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Http\FinanceResource;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Membership\Enums\MemberType;
use App\Modules\Organization\Http\OrganizationSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Keanggotaan, tagihan iuran, dan perpanjangan milik akun yang masuk. */
class MyDuesController extends Controller
{
    use ReadsIdempotencyKey;

    private const PURPOSES = [InvoicePurpose::Renewal, InvoicePurpose::ChapterAnnualDue, InvoicePurpose::RegionalMonthlyDue];

    public function __construct(
        private readonly Standing $standing,
        private readonly DuesResource $resource,
        private readonly FinanceResource $finance,
    ) {}

    public function membership(Request $request): JsonResponse
    {
        $member = $request->user()->memberProfile;
        if ($member === null) {
            return response()->json(['data' => null]);
        }

        $membership = $member->activeMembership()->with('organization')->first();
        $privater = $member->type === MemberType::Privater;
        $locked = $this->standing->isLocked($member);
        $limit = $privater && $membership ? $this->standing->privaterLimit($membership) : null;
        $tariff = $privater ? RenewPrivater::tariff() : null;
        $renewals = $privater ? collect() : MembershipRenewal::query()->where('member_profile_id', $member->id)
            ->orderByDesc('period_year')->orderByDesc('id')->limit(10)->get();

        return response()->json(['data' => [
            'type' => $member->type->value,
            'member_number' => $member->member_number,
            'status' => $member->status->value,
            'organization' => $membership ? OrganizationSummary::forMember($membership->organization) : null,
            'features_locked' => $locked,
            'status_reason' => $locked ? 'Iuran melewati tenggat. Bayar dan tunggu verifikasi untuk membuka kembali fitur anggota.' : null,
            'paid_until' => $membership?->paid_until?->toDateString(),
            'grace_until' => $this->resource->time($limit),
            'reminder_due' => $limit !== null && $this->nearEnd($membership->paid_until->toDateString()),
            'can_renew' => $privater && $tariff !== null && $membership !== null,
            'options' => $tariff === null ? [] : collect($tariff->period_unit === 'tahun' ? [1] : RenewPrivater::PERIODS)
                ->map(fn (int $periods) => ['periods' => $periods, 'unit' => $tariff->period_unit, 'amount' => $tariff->amount * $periods])->all(),
            'renewals' => $renewals->map(fn (MembershipRenewal $r) => $this->resource->renewal($r))->all(),
        ]]);
    }

    /** Tagihan iuran atas nama saya dan atas organisasi yang tagihannya saya bayar. */
    public function dues(Request $request, EffectivePermissions $permissions): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(InvoiceStatus::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $organizations = $permissions->ownOrganizationIds($user, Permission::PayOrgBills);
        $profile = $user->memberProfile?->id;

        $page = Invoice::query()->whereIn('purpose', self::PURPOSES)
            ->where(fn ($q) => $q->whereIn('payer_organization_id', $organizations)
                ->when($profile, fn ($q) => $q->orWhere('payer_member_profile_id', $profile)))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(['organization', 'payerOrganization', 'payerMember', 'payerUser'])
            ->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Invoice $invoice) => $this->finance->invoice($invoice, $user) + [
                'reminder_due' => $this->resource->reminder($invoice, $invoice->due_at, $invoice->purpose === InvoicePurpose::RegionalMonthlyDue
                    || $invoice->reference_type === 'privater_renewals'),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function renew(Request $request, RenewPrivater $renew): JsonResponse
    {
        $data = $request->validate(['periods' => ['required', 'integer', Rule::in(RenewPrivater::PERIODS)]]);
        $renewal = $renew->handle($request->user(), (int) $data['periods'], $this->idempotencyKey($request));

        return $this->respond($request, $renewal, $renewal->wasRecentlyCreated ? 201 : 200);
    }

    private function respond(Request $request, PrivaterRenewal $renewal, int $status): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $renewal->id,
            'periods' => $renewal->periods,
            'unit' => $renewal->period_unit,
            'invoice' => $this->finance->detail($renewal->invoice()->first(), $request->user()),
        ]], $status);
    }

    private function nearEnd(string $paidUntil): bool
    {
        return now('Asia/Jakarta')->addDays(RuleSetting::int('dues.reminder_days_monthly'))->toDateString() >= $paidUntil;
    }
}
