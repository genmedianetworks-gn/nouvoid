<?php

namespace App\Modules\Partners\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\Actions\ListingActions;
use App\Modules\Community\Models\Listing;
use App\Modules\Community\Presenter;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Actions\Applications;
use App\Modules\Partners\Actions\Guarantee;
use App\Modules\Partners\Actions\Placements;
use App\Modules\Partners\Actions\Profile;
use App\Modules\Partners\Actions\Ratings;
use App\Modules\Partners\Actions\Subscriptions;
use App\Modules\Partners\Actions\Vouchers;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\PartnerAccess;
use App\Modules\Partners\PartnerPresenter;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Semua yang dilakukan pemilik usaha atas mitranya sendiri. */
class OwnerController extends Controller
{
    use ReadsIdempotencyKey;

    public function __construct(private readonly PartnerAccess $access, private readonly PartnerPresenter $presenter) {}

    public function regions(): JsonResponse
    {
        return response()->json(['data' => Organization::query()->where('type', OrganizationType::Regional)->orderBy('name')->get(['id', 'name'])]);
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => Partner::query()->where('owner_user_id', $request->user()->id)->with('regional')->orderBy('id')->get()
            ->map(fn (Partner $p) => $this->presenter->owner($p))->all()]);
    }

    public function show(Request $request, Partner $partner): JsonResponse
    {
        $this->access->requireOwner($request->user(), $partner);

        return $this->respond($partner);
    }

    public function store(Request $request, Applications $applications): JsonResponse
    {
        $data = $this->validated($request, 'required') + $request->validate([
            'kind' => ['required', Rule::in(Partner::KINDS)], 'regional_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->respond($applications->create($request->user(), $data), 201);
    }

    public function update(Request $request, Partner $partner, Applications $applications): JsonResponse
    {
        return $this->respond($applications->update($request->user(), $partner, $this->validated($request, 'sometimes')));
    }

    public function document(Request $request, Partner $partner, Applications $applications): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['ktp', 'tampak_depan', 'area_kerja', 'papan_nama', 'stok', 'bukti_toko'])],
            'image' => ['required', 'file', 'max:'.RuleSetting::int('media.max_kb')],
        ]);
        $applications->addDocument($request->user(), $partner, $data['type'], $data['image']);

        return $this->respond($partner, 201);
    }

    public function subscribe(Request $request, Partner $partner, Subscriptions $subscriptions): JsonResponse
    {
        $data = $request->validate(['package_code' => ['required', 'string', 'max:40'], 'terms_accepted' => ['accepted']]);
        $subscription = $subscriptions->subscribe($request->user(), $partner, $data['package_code'], $this->idempotencyKey($request));

        return $this->respond($partner, $subscription->wasRecentlyCreated ? 201 : 200);
    }

    public function quote(Request $request, Partner $partner, Subscriptions $subscriptions): JsonResponse
    {
        $this->access->requireOwner($request->user(), $partner);
        $data = $request->validate(['package_code' => ['required', 'string', 'max:40']]);

        return response()->json(['data' => $subscriptions->quote($partner, $data['package_code'])]);
    }

    public function upgrade(Request $request, Partner $partner, Subscriptions $subscriptions): JsonResponse
    {
        $data = $request->validate(['package_code' => ['required', 'string', 'max:40'], 'terms_accepted' => ['accepted']]);
        $subscription = $subscriptions->upgrade($request->user(), $partner, $data['package_code'], $this->idempotencyKey($request));

        return $this->respond($partner, $subscription->wasRecentlyCreated ? 201 : 200);
    }

    public function cancel(Request $request, Partner $partner, Subscriptions $subscriptions): JsonResponse
    {
        $this->access->requireOwner($request->user(), $partner);
        $subscriptions->cancel($request->user(), $partner);

        return $this->respond($partner);
    }

    public function pin(Request $request, Partner $partner, Placements $placements): JsonResponse
    {
        $data = $request->validate(['thread_id' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->presenter->placement($placements->create($request->user(), $partner, 'pin_thread', $data, null))], 201);
    }

    public function banner(Request $request, Partner $partner, Placements $placements): JsonResponse
    {
        $data = $this->bannerData($request, ['banner_kategori', 'banner_home']);
        $placement = $placements->create($request->user(), $partner, $data['type'], $data, $data['image']);

        return response()->json(['data' => $this->presenter->placement($placement)], 201);
    }

    public function purchase(Request $request, Partner $partner, Placements $placements): JsonResponse
    {
        $type = $request->validate(['type' => ['required', Rule::in(['pin_thread', 'banner_kategori', 'banner_home'])]])['type'];
        $data = $type === 'pin_thread'
            ? $request->validate(['thread_id' => ['required', 'integer', 'min:1']]) + ['image' => null]
            : $this->bannerData($request, [$type]);
        $placement = $placements->purchase($request->user(), $partner, $type, $data, $data['image'], $this->idempotencyKey($request));

        return response()->json(['data' => $this->presenter->placement($placement)], $placement->wasRecentlyCreated ? 201 : 200);
    }

    public function voucher(Request $request, Partner $partner, Vouchers $vouchers): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'], 'terms' => ['required', 'string', 'max:1000'],
            'valid_from' => ['required', 'date_format:Y-m-d'], 'valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:valid_from', 'after_or_equal:today'],
            'quota' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        return response()->json(['data' => $this->presenter->voucher($vouchers->create($request->user(), $partner, $data))], 201);
    }

    public function listing(Request $request, Partner $partner, ListingActions $listings, Presenter $presenter): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(Listing::CATEGORIES)], 'title' => ['required', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:5000'], 'price' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'condition' => ['required', Rule::in(Listing::CONDITIONS)], 'location' => ['required', 'string', 'max:100'],
            'media_ids' => ['sometimes', 'array', 'max:20'], 'media_ids.*' => ['integer', 'min:1'],
        ]);
        $listing = $listings->createForPartner($request->user(), $partner, $data, $this->idempotencyKey($request));

        return response()->json(['data' => $presenter->listing($listing->refresh(), $request->user())], $listing->wasRecentlyCreated ? 201 : 200);
    }

    public function highlight(Request $request, Partner $partner, Profile $profile): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', Rule::in(['katalog', 'testimoni', 'promo'])],
            'images' => ['required', 'array', 'min:1', 'max:10'], 'images.*' => ['file', 'max:'.RuleSetting::int('media.max_kb')],
        ]);
        $profile->highlight($request->user(), $partner, $data['title'], array_values($data['images']));

        return $this->respond($partner, 201);
    }

    public function showcase(Request $request, Partner $partner, Profile $profile): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'], 'listing_ids' => ['required', 'array', 'min:1', 'max:60'], 'listing_ids.*' => ['integer', 'min:1'],
        ]);
        $profile->showcase($request->user(), $partner, $data['name'], array_map('intval', $data['listing_ids']));

        return $this->respond($partner, 201);
    }

    public function stats(Request $request, Partner $partner): JsonResponse
    {
        $this->access->requireOwner($request->user(), $partner);
        $level = $partner->benefit('stats_level')
            ?? throw new DomainError('package_feature_unavailable', 'Statistik tersedia mulai paket PRO.', 403);
        $since = now('Asia/Jakarta')->subDays(29)->toDateString();
        $rows = fn () => DB::table('partner_stats')->where('partner_id', $partner->id)->where('occurred_on', '>=', $since);
        $sums = 'coalesce(sum(profile_views), 0) as profile_views, coalesce(sum(listing_views), 0) as listing_views, coalesce(sum(whatsapp_clicks), 0) as whatsapp_clicks';
        $data = [
            'level' => $level, 'since' => $since, 'totals' => $rows()->selectRaw($sums)->first(),
            'daily' => $rows()->selectRaw("occurred_on as date, {$sums}")->groupBy('occurred_on')->orderBy('occurred_on')->get()->all(),
        ];
        if ($level === 'lengkap') {
            $data['sources'] = $rows()->selectRaw("source, {$sums}")->groupBy('source')->orderBy('source')->get()->all();
            $data['top_listings'] = DB::table('partner_events')->join('listings', 'listings.id', '=', 'partner_events.listing_id')
                ->where('partner_events.partner_id', $partner->id)->where('occurred_on', '>=', $since)
                ->groupBy('listings.id', 'listings.title')->orderByRaw('count(*) desc')->limit(5)
                ->selectRaw('listings.id, listings.title, count(*) as views')->get()->all();
        }

        return response()->json(['data' => $data]);
    }

    public function claim(Request $request, Partner $partner, Guarantee $guarantee): JsonResponse
    {
        return response()->json(['data' => $this->presenter->claim($guarantee->claim($request->user(), $partner))], 201);
    }

    public function appeal(Request $request, Partner $partner, Ratings $ratings): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return response()->json(['data' => $this->presenter->downgrade($ratings->appeal($request->user(), $partner, $data['reason']))]);
    }

    private function bannerData(Request $request, array $types): array
    {
        return $request->validate([
            'type' => ['required', Rule::in($types)], 'starts_at' => ['required', 'date'],
            'forum_category_id' => ['nullable', 'integer', 'min:1'],
            'image' => ['required', 'file', 'max:'.RuleSetting::int('media.max_kb')],
        ]);
    }

    private function validated(Request $request, string $presence): array
    {
        $data = $request->validate([
            'business_name' => [$presence, 'string', 'max:120'],
            'address' => [$presence, 'string', 'max:300'],
            'maps_url' => ['sometimes', 'nullable', 'url:https', 'max:300'],
            'hours' => ['sometimes', 'nullable', 'string', 'max:200'],
            'services' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'whatsapp' => [$presence, 'string', 'regex:/^(\+62|62|0)8[0-9]{7,12}$/'],
        ]);
        if (isset($data['whatsapp'])) {
            $data['whatsapp'] = preg_replace('/^(\+62|0)/', '62', $data['whatsapp']);
        }

        return $data;
    }

    private function respond(Partner $partner, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->presenter->owner($partner->refresh())], $status);
    }
}
