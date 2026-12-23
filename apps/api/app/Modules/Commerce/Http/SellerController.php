<?php

namespace App\Modules\Commerce\Http;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Models\ShippingRate;
use App\Modules\Commerce\ShopAccess;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Tarif kirim dan kas merchandise organisasi penjual. */
class SellerController extends Controller
{
    public function __construct(
        private readonly ShopAccess $access,
        private readonly ShopResource $resource,
        private readonly FinanceAccess $finance,
    ) {}

    public function rates(Request $request, Organization $organization): JsonResponse
    {
        abort_unless($this->access->canSell($request->user(), $organization), 403);

        return response()->json(['data' => ShippingRate::query()->where('organization_id', $organization->id)->orderBy('id')->get()
            ->map(fn (ShippingRate $rate) => $this->resource->rate($rate))]);
    }

    public function addRate(Request $request, Organization $organization): JsonResponse
    {
        abort_unless($this->access->canSell($request->user(), $organization), 403);
        $data = $this->rateData($request, 'required');
        $rate = DB::transaction(function () use ($request, $organization, $data) {
            $rate = ShippingRate::query()->create($data + ['organization_id' => $organization->id])->refresh();
            AuditLog::record($request->user(), 'shipping_rate.created', $rate, $organization->id);

            return $rate;
        });

        return response()->json(['data' => $this->resource->rate($rate)], 201);
    }

    public function updateRate(Request $request, ShippingRate $shippingRate): JsonResponse
    {
        $organization = Organization::query()->findOrFail($shippingRate->organization_id);
        abort_unless($this->access->canSell($request->user(), $organization), 404);
        $data = $this->rateData($request, 'sometimes');
        DB::transaction(function () use ($request, $shippingRate, $data) {
            $before = $shippingRate->attributesToArray();
            $shippingRate->update($data);
            AuditLog::record($request->user(), 'shipping_rate.updated', $shippingRate, $shippingRate->organization_id, $before);
        });

        return response()->json(['data' => $this->resource->rate($shippingRate)]);
    }

    public function cash(Request $request, Organization $organization, Ledger $ledger): JsonResponse
    {
        abort_unless($this->finance->canViewBook($request->user(), $organization), 403);
        $account = $this->account($organization);

        return response()->json(['data' => $account === null ? null : $this->shape($account) + [
            'balance' => $ledger->balance($account),
            ...$ledger->summary([$organization->id], $account->id),
        ]]);
    }

    public function openCash(Request $request, Organization $organization): JsonResponse
    {
        abort_unless($this->finance->canRecordCash($request->user(), $organization), 403);
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:40'],
            'account_holder' => ['required', 'string', 'max:150'],
        ]);
        $account = DB::transaction(function () use ($request, $organization, $data) {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            if ($this->account($organization) !== null) {
                throw new DomainError('account_exists', 'Kas merchandise sudah ada.', 409);
            }
            $account = FinancialAccount::query()->create($data + [
                'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
                'name' => 'Kas merchandise', 'type' => 'merchandise',
            ]);
            AuditLog::record($request->user(), 'merchandise_cash.opened', $account, $organization->id);

            return $account;
        });

        return response()->json(['data' => $this->shape($account)], 201);
    }

    private function account(Organization $organization): ?FinancialAccount
    {
        return FinancialAccount::query()->where('organization_id', $organization->id)->where('type', 'merchandise')->where('status', 'aktif')->first();
    }

    private function shape(FinancialAccount $account): array
    {
        return $account->only(['id', 'name', 'bank_name', 'account_number', 'account_holder']);
    }

    private function rateData(Request $request, string $presence): array
    {
        return $request->validate([
            'name' => [$presence, 'string', 'max:100'],
            'fee' => [$presence, 'integer', 'min:0', 'max:100000000'],
            'is_pickup' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
