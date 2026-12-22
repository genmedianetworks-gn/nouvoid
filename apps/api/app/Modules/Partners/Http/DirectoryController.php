<?php

namespace App\Modules\Partners\Http;

use App\Http\Controllers\Controller;
use App\Modules\Membership\Http\RespondsWithPages;
use App\Modules\Partners\Actions\Engagement;
use App\Modules\Partners\Actions\Placements;
use App\Modules\Partners\Catalog;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerPackage;
use App\Modules\Partners\Models\PartnerReview;
use App\Modules\Partners\PartnerPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Bagian publik: paket, direktori, profil, ulasan, dan banner. */
class DirectoryController extends Controller
{
    use RespondsWithPages;

    public function __construct(private readonly PartnerPresenter $presenter) {}

    public function packages(Catalog $catalog): JsonResponse
    {
        return response()->json(['data' => PartnerPackage::onSale()->map(fn (PartnerPackage $p) => $catalog->shape($p))->all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'kind' => ['sometimes', Rule::in(Partner::KINDS)], 'regional_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $page = Partner::query()->where('status', 'lolos')->with('regional')
            ->when($filters['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->when($filters['regional_id'] ?? null, fn ($q, $id) => $q->where('regional_id', $id))
            ->when($filters['q'] ?? null, fn ($q, $text) => $q->where('business_name', 'ilike', '%'.addcslashes($text, '%_\\').'%'))
            // Prioritas hanya selama langganan aktif.
            ->orderByRaw("coalesce((select (p.benefits->>'search_priority')::int + 1 from partner_subscriptions s
                join partner_packages p on p.id = s.package_id
                where s.partner_id = partners.id and s.status = 'aktif' and s.starts_at <= ? and s.ends_at > ?
                and partners.badge_hold_at is null order by s.id desc limit 1), 0) desc", [now(), now()])
            ->orderBy('business_name')->orderBy('id')->paginate(20);

        return $this->page($page, fn (Partner $p) => $this->presenter->card($p));
    }

    public function show(Request $request, Partner $partner, Engagement $engagement): JsonResponse
    {
        abort_unless($partner->status === 'lolos', 404);
        $viewer = auth('sanctum')->user();
        $engagement->view($partner, $viewer, (string) $request->query('source', 'langsung'));

        return response()->json(['data' => $this->presenter->detail($partner, $viewer)]);
    }

    public function reviews(Request $request, Partner $partner): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        abort_unless($partner->status === 'lolos', 404);
        $viewer = auth('sanctum')->user();
        $page = PartnerReview::query()->where('partner_id', $partner->id)->where('status', 'terbit')->with('member')->orderByDesc('id')->paginate(20);

        return $this->page($page, fn (PartnerReview $r) => $this->presenter->review($r, $viewer));
    }

    public function banners(Request $request, Placements $placements): JsonResponse
    {
        $data = $request->validate(['target' => ['required', 'string', 'regex:/^(home|[0-9]{1,18})$/']]);
        $query = $placements->live()->with('partner')->orderBy('id');
        $banners = $data['target'] === 'home'
            ? $query->where('type', 'banner_home')->get()
            : $query->where('type', 'banner_kategori')->where('forum_category_id', (int) $data['target'])->get();
        // Banner home bergiliran: urutan bergeser tiap jam.
        $offset = $banners->count() ? intdiv(now()->timestamp, 3600) % $banners->count() : 0;

        return response()->json(['data' => $banners->slice($offset)->concat($banners->take($offset))
            ->map(fn ($p) => $this->presenter->banner($p))->values()->all()]);
    }
}
