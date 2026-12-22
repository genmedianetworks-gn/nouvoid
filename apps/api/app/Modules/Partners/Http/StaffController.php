<?php

namespace App\Modules\Partners\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Partners\Actions\Applications;
use App\Modules\Partners\Actions\Guarantee;
use App\Modules\Partners\Actions\Placements;
use App\Modules\Partners\Actions\Profile;
use App\Modules\Partners\Actions\Ratings;
use App\Modules\Partners\Actions\Revoke;
use App\Modules\Partners\Actions\Subscriptions;
use App\Modules\Partners\Actions\Vouchers;
use App\Modules\Partners\Models\GuaranteeClaim;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\Placement;
use App\Modules\Partners\Models\RatingDowngrade;
use App\Modules\Partners\Models\Voucher;
use App\Modules\Partners\PartnerAccess;
use App\Modules\Partners\PartnerPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Divisi mitra pusat, masukan regional, dan pencatatan pengembalian oleh bendahara pusat. */
class StaffController extends Controller
{
    public function __construct(private readonly PartnerAccess $access, private readonly PartnerPresenter $presenter) {}

    public function queue(Request $request): JsonResponse
    {
        $user = $request->user();
        $national = $this->access->hasNational($user, Permission::ReviewPartnerDocuments);
        $approver = $this->access->hasNational($user, Permission::ApprovePartnerMaterial);
        $treasurer = $this->access->hasNational($user, Permission::VerifyPayments);
        $regions = $this->access->localRegionalIds($user);
        abort_unless($national || $approver || $treasurer || $regions !== [], 403);

        $waiting = Partner::query()->where('status', '!=', 'dicabut')->with('regional', 'owner')
            ->where(fn ($q) => $q->whereNotNull('badge_hold_at')->orWhereHas('subscriptions', fn ($s) => $s->where('status', 'pemeriksaan_berkas')))
            ->when(! $national, fn ($q) => $q->whereIn('regional_id', $regions))
            ->orderBy('id')->limit(100)->get();
        $claims = GuaranteeClaim::query()->whereIn('status', array_merge($national ? ['diajukan'] : [], $treasurer ? ['disetujui'] : []))
            ->orderBy('id')->limit(100)->get();

        return response()->json(['data' => [
            'applications' => $waiting->map(fn (Partner $p) => $this->presenter->application($p, $national))->all(),
            'placements' => $approver ? Placement::query()->where('status', 'diajukan')->where('ends_at', '>', now())->orderBy('starts_at')->limit(100)->get()
                ->map(fn (Placement $p) => $this->presenter->placement($p) + ['partner_id' => $p->partner_id])->all() : [],
            'vouchers' => $approver ? Voucher::query()->where('status', 'diajukan')->with('partner')->orderBy('id')->limit(100)->get()
                ->map(fn (Voucher $v) => $this->presenter->voucher($v))->all() : [],
            'claims' => $claims->map(fn (GuaranteeClaim $c) => $this->presenter->claim($c))->all(),
            'downgrades' => $this->access->hasNational($user, Permission::RevokePartners)
                ? RatingDowngrade::query()->where('status', 'banding')->orderBy('id')->get()->map(fn ($d) => $this->presenter->downgrade($d))->all() : [],
            'can' => ['review' => $national, 'approve_material' => $approver, 'record_refund' => $treasurer, 'local_input' => $regions !== []],
        ]]);
    }

    public function approve(Request $request, Partner $partner, Subscriptions $subscriptions): JsonResponse
    {
        return $this->application($subscriptions->approve($request->user(), $partner));
    }

    public function reject(Request $request, Partner $partner, Subscriptions $subscriptions): JsonResponse
    {
        return $this->application($subscriptions->reject($request->user(), $partner, $this->reason($request)));
    }

    public function regionalInput(Request $request, Partner $partner, Applications $applications): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $applications->regionalNote($request->user(), $partner, $data['note']);

        return response()->json(['data' => ['id' => $partner->id, 'regional_note' => $data['note']]]);
    }

    public function revoke(Request $request, Partner $partner, Revoke $revoke): JsonResponse
    {
        return $this->application($revoke->handle($request->user(), $partner, $this->reason($request)));
    }

    public function connect(Request $request, Partner $partner, Applications $applications): JsonResponse
    {
        $data = $request->validate(['member_id' => ['required', 'integer', 'exists:member_profiles,id']]);
        $applications->connect($request->user(), $partner, (int) $data['member_id']);

        return response()->json(['data' => ['connected' => true]], 201);
    }

    public function archiveListings(Request $request, Partner $partner, Profile $profile): JsonResponse
    {
        return response()->json(['data' => ['archived' => $profile->archiveListings($request->user(), $partner)]]);
    }

    public function benefitUsage(Request $request, Partner $partner, Profile $profile): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['liputan', 'diskon_booth', 'booth_utama'])], 'reference' => ['required', 'string', 'max:200'],
            'used_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'value' => ['sometimes', 'integer', 'min:0'],
        ]);
        $profile->benefitUsage($request->user(), $partner, $data);

        return response()->json(['data' => ['recorded' => true]], 201);
    }

    public function decidePlacement(Request $request, Placement $placement, string $decision, Placements $placements): JsonResponse
    {
        $approve = $decision === 'approve';
        $decided = $placements->decide($request->user(), $placement, $approve, $approve ? null : $this->reason($request));

        return response()->json(['data' => $this->presenter->placement($decided)]);
    }

    public function decideVoucher(Request $request, Voucher $voucher, string $decision, Vouchers $vouchers): JsonResponse
    {
        $approve = $decision === 'approve';
        $decided = $vouchers->decide($request->user(), $voucher, $approve, $approve ? null : $this->reason($request));

        return response()->json(['data' => $this->presenter->voucher($decided) + ['status' => $decided->status]]);
    }

    public function decideClaim(Request $request, GuaranteeClaim $claim, Guarantee $guarantee): JsonResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'reason' => ['required_if:approve,false', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->presenter->claim($guarantee->decide($request->user(), $claim, (bool) $data['approve'], $data['reason'] ?? null))]);
    }

    public function recordRefund(Request $request, GuaranteeClaim $claim, Guarantee $guarantee): JsonResponse
    {
        $data = $request->validate([
            'bank_reference' => ['required', 'string', 'max:64'], 'transferred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        return response()->json(['data' => $this->presenter->claim($guarantee->recordRefund($request->user(), $claim, $data['bank_reference'], $data['transferred_on']))]);
    }

    public function decideDowngrade(Request $request, RatingDowngrade $downgrade, Ratings $ratings): JsonResponse
    {
        $data = $request->validate(['uphold' => ['required', 'boolean']]);

        return response()->json(['data' => $this->presenter->downgrade($ratings->decide($request->user(), $downgrade, (bool) $data['uphold']))]);
    }

    /** Tanda kategori forum yang relevan untuk pin dan banner mitra. */
    public function relevance(Request $request, ForumCategory $forumCategory): JsonResponse
    {
        $this->access->requireStaff($request->user(), Permission::ApprovePartnerMaterial);
        $data = $request->validate(['bengkel' => ['required', 'boolean'], 'toko' => ['required', 'boolean']]);
        $before = $forumCategory->attributesToArray();
        $forumCategory->forceFill(['relevant_bengkel' => $data['bengkel'], 'relevant_toko' => $data['toko']])->save();
        AuditLog::record($request->user(), 'forum_category.partner_relevance', $forumCategory, $forumCategory->organization_id, $before);

        return response()->json(['data' => ['id' => $forumCategory->id, 'bengkel' => (bool) $data['bengkel'], 'toko' => (bool) $data['toko']]]);
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
    }

    private function application(Partner $partner): JsonResponse
    {
        return response()->json(['data' => $this->presenter->application($partner->refresh(), true)]);
    }
}
