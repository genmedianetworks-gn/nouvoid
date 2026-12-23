<?php

namespace App\Modules\Commerce\Http;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Actions\CatalogService;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\ShippingRate;
use App\Modules\Commerce\ShopAccess;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Katalog untuk siapa pun sesuai visibilitas, dan pengelolaannya oleh penjual. */
class CatalogController extends Controller
{
    public function __construct(private readonly ShopAccess $access, private readonly ShopResource $resource) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'organization_id' => ['sometimes', 'integer'], 'q' => ['sometimes', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user('sanctum');
        $member = $this->access->isMember($user);
        $chapter = $member ? $user->memberProfile->activeMembership?->organization_id : null;

        $query = Product::query()->where('status', 'aktif')
            ->whereHas('organization', fn ($q) => $q->where('status', 'aktif'))
            ->where(fn (Builder $q) => $q->where('visibility', 'publik')
                ->when($member, fn ($q) => $q->orWhere('visibility', 'anggota'))
                ->when($chapter, fn ($q) => $q->orWhere(fn ($own) => $own->where('visibility', 'chapter')->where('organization_id', $chapter))))
            ->when($filters['organization_id'] ?? null, fn ($q, $id) => $q->where('organization_id', $id))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where('name', 'ilike', '%'.addcslashes($term, '%_\\').'%'));

        return $this->page($request, $query);
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        $user = $request->user('sanctum');
        abort_unless($this->access->canViewProduct($user, $product), 404);

        return response()->json(['data' => $this->resource->product($product, $user) + [
            'shipping_rates' => ShippingRate::query()->where('organization_id', $product->organization_id)->where('is_active', true)
                ->orderBy('id')->get()->map(fn (ShippingRate $rate) => $this->resource->rate($rate)),
        ]]);
    }

    /** Semua produk organisasi, termasuk draf dan arsip. */
    public function managed(Request $request, Organization $organization): JsonResponse
    {
        abort_unless($this->access->canSell($request->user(), $organization), 403);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        return $this->page($request, Product::query()->where('organization_id', $organization->id));
    }

    public function store(Request $request, Organization $organization, CatalogService $catalog): JsonResponse
    {
        abort_unless($this->access->canSell($request->user(), $organization), 403);
        $product = $catalog->create($request->user(), $organization, $this->productData($request, 'required'));

        return response()->json(['data' => $this->resource->product($product, $request->user())], 201);
    }

    public function update(Request $request, Product $product, CatalogService $catalog): JsonResponse
    {
        $this->manage($request, $product);
        $product = $catalog->update($request->user(), $product, $this->productData($request, 'sometimes'));

        return response()->json(['data' => $this->resource->product($product, $request->user())]);
    }

    public function destroy(Request $request, Product $product, CatalogService $catalog): Response
    {
        $this->manage($request, $product);
        $catalog->remove($request->user(), $product);

        return response()->noContent();
    }

    public function addVariant(Request $request, Product $product, CatalogService $catalog): JsonResponse
    {
        $this->manage($request, $product);
        $variant = $catalog->addVariant($request->user(), $product, $this->variantData($request, 'required'));

        return response()->json(['data' => $this->resource->variant($variant->product, $variant, true)], 201);
    }

    public function updateVariant(Request $request, ProductVariant $variant, CatalogService $catalog): JsonResponse
    {
        $this->manage($request, $variant->product);
        $variant = $catalog->updateVariant($request->user(), $variant, $this->variantData($request, 'sometimes'));

        return response()->json(['data' => $this->resource->variant($variant->product, $variant, true)]);
    }

    public function destroyVariant(Request $request, ProductVariant $variant, CatalogService $catalog): Response
    {
        $this->manage($request, $variant->product);
        $catalog->removeVariant($request->user(), $variant);

        return response()->noContent();
    }

    private function manage(Request $request, Product $product): void
    {
        $user = $request->user();
        abort_unless($this->access->canViewProduct($user, $product), 404);
        abort_unless($this->access->canSell($user, $product->organization), 403);
    }

    private function productData(Request $request, string $presence): array
    {
        return $request->validate([
            'name' => [$presence, 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'base_price' => [$presence, 'integer', 'min:1', 'max:1000000000'],
            'mode' => [$presence, Rule::in(['stok', 'preorder'])],
            'preorder_closes_at' => ['nullable', 'date'],
            'preorder_quota' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'size_surcharges' => ['sometimes', 'array'],
            'size_surcharges.*' => ['integer', 'min:0', 'max:1000000000'],
            'long_sleeve_surcharge' => ['sometimes', 'integer', 'min:0', 'max:1000000000'],
            'visibility' => ['sometimes', Rule::in(['publik', 'anggota', 'chapter'])],
            'status' => ['sometimes', Rule::in(['draf', 'aktif', 'diarsipkan'])],
            'media_ids' => ['sometimes', 'array'],
            'media_ids.*' => ['integer'],
        ]);
    }

    private function variantData(Request $request, string $presence): array
    {
        return $request->validate([
            'sku' => [$presence, 'string', 'max:40'],
            'size' => ['nullable', Rule::in(Product::SIZES)],
            'sleeve' => ['nullable', Rule::in(['pendek', 'panjang'])],
            'color' => ['nullable', 'string', 'max:40'],
            'stock' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            // Diabaikan untuk varian berukuran: server yang menghitung.
            'price_delta' => ['sometimes', 'integer', 'min:-1000000000', 'max:1000000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function page(Request $request, Builder $query): JsonResponse
    {
        $page = $query->with(['organization', 'variants'])->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Product $product) => $this->resource->product($product, $request->user('sanctum'))),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }
}
