<?php

namespace App\Modules\Community\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\Actions\ListingActions;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\Listing;
use App\Modules\Community\Presenter;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use App\Modules\Membership\Http\RespondsWithPages;
use App\Modules\Moderation\Blocks;
use App\Modules\Partners\Actions\Engagement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ListingController extends Controller
{
    use ReadsIdempotencyKey, RespondsWithPages;

    private const SORTS = ['newest' => ['created_at', 'desc'], 'price_asc' => ['price', 'asc'], 'price_desc' => ['price', 'desc']];

    public function __construct(
        private readonly ForumAccess $access,
        private readonly ListingActions $listings,
        private readonly Presenter $presenter,
    ) {}

    public function index(Request $request, Blocks $blocks): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['sometimes', 'string', 'max:100'],
            'category' => ['sometimes', Rule::in(Listing::CATEGORIES)],
            'condition' => ['sometimes', Rule::in(Listing::CONDITIONS)],
            'min_price' => ['sometimes', 'integer', 'min:0'],
            'max_price' => ['sometimes', 'integer', 'min:0'],
            'location' => ['sometimes', 'string', 'max:100'],
            'organization_id' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', Rule::in(array_keys(self::SORTS))],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $this->access->member($user);
        [$column, $direction] = self::SORTS[$filters['sort'] ?? 'newest'];
        // % dan _ dari pengguna dicari apa adanya.
        $like = fn (string $text) => '%'.addcslashes($text, '%_\\').'%';

        $query = Listing::query()->onSale()->with('author', 'media', 'partner')
            ->when($filters['q'] ?? null, fn ($q, $text) => $q->where(fn ($w) => $w->where('title', 'ilike', $like($text))->orWhere('description', 'ilike', $like($text))))
            ->when($filters['category'] ?? null, fn ($q, $value) => $q->where('category', $value))
            ->when($filters['condition'] ?? null, fn ($q, $value) => $q->where('condition', $value))
            ->when(isset($filters['min_price']), fn ($q) => $q->where('price', '>=', $filters['min_price']))
            ->when(isset($filters['max_price']), fn ($q) => $q->where('price', '<=', $filters['max_price']))
            ->when($filters['location'] ?? null, fn ($q, $text) => $q->where('location', 'ilike', $like($text)))
            ->when($filters['organization_id'] ?? null, fn ($q, $value) => $q->where('organization_id', $value))
            // Prioritas pencarian hanya berlaku selama langganan mitra aktif.
            ->when(($filters['sort'] ?? 'newest') === 'newest', fn ($q) => $q->orderByRaw("coalesce((select (p.benefits->>'search_priority')::int from partner_subscriptions s
                join partner_packages p on p.id = s.package_id join partners m on m.id = s.partner_id
                where s.partner_id = listings.partner_id and s.status = 'aktif' and s.starts_at <= ? and s.ends_at > ?
                and m.badge_hold_at is null order by s.id desc limit 1), 0) desc", [now(), now()]))
            ->orderBy($column, $direction)->orderByDesc('id');

        return $this->page($blocks->exclude($query, $user->id)->paginate(20), fn (Listing $l) => $this->presenter->listing($l, $user));
    }

    public function mine(Request $request): JsonResponse
    {
        $request->validate(['status' => ['sometimes', Rule::in(['aktif', 'terjual', 'ditutup'])], 'page' => ['sometimes', 'integer', 'min:1']]);
        $user = $request->user();
        $member = $this->access->member($user);
        $this->listings->expire($user->id);

        $page = Listing::query()->where('seller_member_id', $member->id)->with('author', 'media')
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('id')->paginate(20);

        return $this->page($page, fn (Listing $l) => $this->presenter->listing($l, $user));
    }

    public function show(Request $request, Listing $listing, Blocks $blocks): JsonResponse
    {
        $user = $request->user();
        $this->access->member($user);
        $own = $listing->seller_user_id === $user->id;
        $visible = $own || $this->access->canModerate($user, $listing->organization_id)
            || (! $listing->isHidden() && $listing->effectiveStatus() !== 'ditutup'
                && ! in_array($listing->seller_user_id, $blocks->hiddenFrom($user->id), true));
        abort_unless($visible, 404);
        if ($listing->partner_id) {
            app(Engagement::class)->view($listing->partner, $user, (string) $request->query('source', 'langsung'), $listing->id);
        }

        return $this->respond($request, $listing);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, 'required');
        $listing = $this->listings->create($request->user(), $data, $this->idempotencyKey($request));

        return $this->respond($request, $listing, $listing->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, Listing $listing): JsonResponse
    {
        return $this->respond($request, $this->listings->update($request->user(), $listing, $this->validated($request, 'sometimes')));
    }

    public function sold(Request $request, Listing $listing): JsonResponse
    {
        return $this->respond($request, $this->listings->sold($request->user(), $listing));
    }

    public function close(Request $request, Listing $listing): JsonResponse
    {
        return $this->respond($request, $this->listings->close($request->user(), $listing));
    }

    public function renew(Request $request, Listing $listing): JsonResponse
    {
        return $this->respond($request, $this->listings->renew($request->user(), $listing));
    }

    private function validated(Request $request, string $presence): array
    {
        $data = $request->validate([
            'category' => [$presence, Rule::in(Listing::CATEGORIES)],
            'title' => [$presence, 'string', 'max:120'],
            'description' => [$presence, 'string', 'max:5000'],
            'price' => [$presence, 'required', 'integer', 'min:1', 'max:999999999999'],
            'condition' => [$presence, Rule::in(Listing::CONDITIONS)],
            'location' => [$presence, 'string', 'max:100'],
            // Mengisi nomor berarti setuju ditampilkan ke anggota.
            'whatsapp' => ['sometimes', 'nullable', 'string', 'regex:/^(\+62|62|0)8[0-9]{7,12}$/'],
            'media_ids' => ['sometimes', 'array', 'max:20'],
            'media_ids.*' => ['integer', 'min:1'],
        ]);
        if (isset($data['whatsapp'])) {
            $data['whatsapp'] = preg_replace('/^(\+62|0)/', '62', $data['whatsapp']);
        }

        return $data;
    }

    private function respond(Request $request, Listing $listing, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->presenter->listing($listing->refresh(), $request->user())], $status);
    }
}
