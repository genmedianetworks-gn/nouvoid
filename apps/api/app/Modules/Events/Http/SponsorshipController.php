<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Modules\Events\Actions\Sponsorships;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Events\Models\SponsorshipAgreement;
use App\Modules\Events\Models\SponsorshipDeliverable;
use App\Modules\Events\Models\SponsorshipPublicProof;
use App\Modules\Events\Models\SponsorshipTier;
use App\Modules\Events\SponsorshipAccess;
use App\Modules\Finance\FinanceAccess;
use App\Modules\Finance\Http\FinanceResource;
use App\Modules\Finance\Models\LedgerEntry;
use App\Modules\Organization\Models\Organization;
use App\Support\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SponsorshipController extends Controller
{
    public function __construct(
        private readonly EventAccess $events,
        private readonly SponsorshipAccess $access,
        private readonly Sponsorships $sponsorships,
        private readonly EventMoneyResource $resource,
    ) {}

    public function tiers(Request $request, Event $event): JsonResponse
    {
        abort_unless($this->events->canView($request->user('sanctum'), $event), 404);

        return response()->json([
            'data' => SponsorshipTier::query()->where('event_id', $event->id)->orderByDesc('min_amount')->get()
                ->map(fn (SponsorshipTier $tier) => $this->resource->tier($tier)),
            'can_manage' => ($user = $request->user('sanctum')) !== null && $this->events->canEdit($user, $event),
        ]);
    }

    public function addTier(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $tier = $this->sponsorships->saveTier($request->user(), $event, null, $this->tierData($request, 'required'));

        return response()->json(['data' => $this->resource->tier($tier)], 201);
    }

    public function updateTier(Request $request, SponsorshipTier $tier): JsonResponse
    {
        $this->allow($request, $tier->event, $this->events->canEdit($request->user(), $tier->event));
        $tier = $this->sponsorships->saveTier($request->user(), $tier->event, $tier, $this->tierData($request, 'sometimes'));

        return response()->json(['data' => $this->resource->tier($tier)]);
    }

    public function deleteTier(Request $request, SponsorshipTier $tier): JsonResponse
    {
        $this->allow($request, $tier->event, $this->events->canEdit($request->user(), $tier->event));
        $this->sponsorships->deleteTier($request->user(), $tier);

        return response()->json(null, 204);
    }

    public function index(Request $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $this->allow($request, $event, $this->access->canListAll($user, $event));
        $rows = Sponsorship::query()->where('event_id', $event->id)->orderByDesc('id')->get();

        return response()->json([
            'data' => $rows->map(fn (Sponsorship $s) => $this->resource->sponsorship($s, $user)),
            'can_record' => $this->access->canRecord($user, $event),
        ]);
    }

    public function store(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->access->canRecord($request->user(), $event));
        $data = $request->validate([
            'tier_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in(['dana', 'barang_jasa'])],
            'committed_amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'sponsor_name' => ['required_without:partner_id', 'nullable', 'string', 'max:150'],
            'sponsor_email' => ['nullable', 'email', 'max:254'],
            'account_email' => ['nullable', 'email', 'max:254'],
            'partner_id' => ['nullable', 'integer'],
            'surplus_transfer_allowed' => ['sometimes', 'boolean'],
        ]);
        $data['committed_amount'] = (int) $data['committed_amount'];
        $sponsorship = $this->sponsorships->record($request->user(), $event, $data);

        return $this->respond($request, $sponsorship, 201);
    }

    public function show(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        abort_unless($this->access->canView($request->user(), $sponsorship), 404);
        // Sponsorship lain dari email yang sama ditawarkan untuk ditautkan, bukan ditautkan otomatis.
        $related = $sponsorship->sponsor_email !== null && $this->access->canLink($request->user(), $sponsorship->event)
            ? Sponsorship::query()->where('organization_id', $sponsorship->organization_id)->whereKeyNot($sponsorship->id)
                ->whereRaw('lower(sponsor_email) = ?', [mb_strtolower($sponsorship->sponsor_email)])->with('event')->get()
                ->map(fn (Sponsorship $s) => ['id' => $s->id, 'event' => $s->event->title, 'has_account' => $s->sponsor_user_id !== null])->all()
            : [];

        return response()->json(['data' => $this->resource->sponsorship($sponsorship, $request->user()) + ['related' => $related]]);
    }

    public function agree(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        $this->allow($request, $sponsorship->event, $this->events->canManage($request->user(), $sponsorship->event));

        return $this->respond($request, $this->sponsorships->agree($request->user(), $sponsorship));
    }

    public function cancel(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        $this->allow($request, $sponsorship->event, $this->events->canManage($request->user(), $sponsorship->event));
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->respond($request, $this->sponsorships->cancel($request->user(), $sponsorship, $data['reason']));
    }

    public function invoice(Request $request, Sponsorship $sponsorship, FinanceResource $finance): JsonResponse
    {
        $this->allow($request, $sponsorship->event, $this->events->canHandleCash($request->user(), $sponsorship->event));
        $invoice = $this->sponsorships->invoice($request->user(), $sponsorship);

        return response()->json(['data' => $finance->invoice($invoice, $request->user())], 201);
    }

    public function receive(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        $event = $sponsorship->event;
        $this->allow($request, $event, $this->events->canHandleCash($request->user(), $event) || $this->events->canEdit($request->user(), $event));
        $data = $request->validate([
            'value' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'description' => ['required', 'string', 'max:500'],
            'received_on' => ['required', 'date_format:Y-m-d'],
            'photo' => ['nullable', 'file', 'max:'.PrivateFiles::MAX_KB],
        ]);
        $data['value'] = (int) $data['value'];
        $this->sponsorships->receive($request->user(), $sponsorship, $data, $request->file('photo'));

        return $this->respond($request, $sponsorship->refresh(), 201);
    }

    public function addAgreement(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        $this->allow($request, $sponsorship->event, $this->access->canRecord($request->user(), $sponsorship->event));
        $request->validate(['file' => ['required', 'file', 'max:'.PrivateFiles::MAX_KB]]);
        $agreement = $this->sponsorships->addAgreement($request->user(), $sponsorship, $request->file('file'));

        return response()->json(['data' => ['id' => $agreement->id]], 201);
    }

    public function agreementUrl(Request $request, SponsorshipAgreement $agreement): JsonResponse
    {
        abort_unless($this->access->canViewAgreement($request->user(), $agreement->sponsorship), 404);

        return response()->json(['data' => PrivateFiles::temporaryUrl($agreement->disk, $agreement->path)]);
    }

    public function decide(Request $request, SponsorshipDeliverable $deliverable): JsonResponse
    {
        $sponsorship = $deliverable->sponsorship;
        $this->allow($request, $sponsorship->event, $this->events->canEdit($request->user(), $sponsorship->event));
        $data = $request->validate([
            'status' => ['required', Rule::in(['dipenuhi', 'tidak_dipenuhi'])],
            'note' => ['nullable', 'string', 'max:500'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.PrivateFiles::MAX_KB],
        ]);
        $this->sponsorships->decideDeliverable($request->user(), $deliverable, $data['status'], $data['note'] ?? null, $request->file('photo'));

        return $this->respond($request, $sponsorship->refresh());
    }

    public function deliverableProof(Request $request, SponsorshipDeliverable $deliverable): JsonResponse
    {
        abort_unless($this->access->canView($request->user(), $deliverable->sponsorship) && $deliverable->path !== null, 404);

        return response()->json(['data' => PrivateFiles::temporaryUrl($deliverable->disk, $deliverable->path)]);
    }

    public function link(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        $this->allow($request, $sponsorship->event, $this->access->canLink($request->user(), $sponsorship->event));
        $data = $request->validate(['email' => ['required', 'email', 'max:254'], 'reason' => ['nullable', 'string', 'max:500']]);

        return $this->respond($request, $this->sponsorships->linkAccount($request->user(), $sponsorship, $data['email'], $data['reason'] ?? null));
    }

    public function notified(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        $this->allow($request, $sponsorship->event, $this->access->canRecord($request->user(), $sponsorship->event));

        return $this->respond($request, $this->sponsorships->markNotified($request->user(), $sponsorship));
    }

    public function addPublicProof(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        $this->allow($request, $sponsorship->event, $this->events->canHandleCash($request->user(), $sponsorship->event));
        $data = $request->validate(['payment_id' => ['required', 'integer'], 'file' => ['required', 'file', 'max:'.PrivateFiles::MAX_KB]]);
        $proof = $this->sponsorships->addPublicProof($request->user(), $sponsorship, (int) $data['payment_id'], $request->file('file'));

        return response()->json(['data' => ['id' => $proof->id]], 201);
    }

    /** Salinan tersamar, terbuka hanya setelah laporan eventnya terbit (keputusan 7A-5). */
    public function publicProof(Request $request, SponsorshipPublicProof $publicProof): JsonResponse
    {
        $event = $publicProof->sponsorship->event;
        abort_unless($this->events->canView($request->user('sanctum'), $event)
            && OrgReport::query()->where('event_id', $event->id)->where('status', 'terbit')->exists(), 404);

        return response()->json(['data' => PrivateFiles::temporaryUrl($publicProof->disk, $publicProof->path)]);
    }

    /** Halaman sponsor: hanya sponsorship yang ditautkan ke akun ini. */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => Sponsorship::query()->where('sponsor_user_id', $user->id)->orderByDesc('id')->get()
            ->map(fn (Sponsorship $s) => $this->resource->sponsorship($s, $user) + ['fund_usage' => $this->usage($s->event)])]);
    }

    public function mineShow(Request $request, Sponsorship $sponsorship): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->access->isSponsor($user, $sponsorship), 404);

        return response()->json(['data' => $this->resource->sponsorship($sponsorship, $user) + ['fund_usage' => $this->usage($sponsorship->event)]]);
    }

    public function report(Request $request, FinanceAccess $finance): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'event_id' => ['sometimes', 'integer'], 'sponsorship_id' => ['sometimes', 'integer'], 'regional_id' => ['sometimes', 'integer'],
        ]);
        $central = $finance->isOfficer($user, Organization::national());
        $rows = Sponsorship::query()->with(['event.organization', 'tier'])->where('status', '!=', 'batal')
            ->when($data['event_id'] ?? null, fn ($q, $id) => $q->where('event_id', $id))
            ->when($data['sponsorship_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($data['regional_id'] ?? null, fn ($q, $id) => $q->whereHas('event.organization',
                fn ($o) => $o->where(fn ($w) => $w->where('id', $id)->orWhere('parent_id', $id))))
            ->orderByDesc('id')->get()
            ->filter(fn (Sponsorship $s) => $central || $finance->isOfficer($user, $s->event->organization))->values();
        $eventFunds = [];

        return response()->json([
            'data' => $rows->map(function (Sponsorship $s) use (&$eventFunds) {
                $eventFunds[$s->event_id] ??= $this->usage($s->event)['income'];
                $money = $s->kind === 'dana' ? $s->received_amount : 0;

                return [
                    'sponsorship_id' => $s->id, 'event_id' => $s->event_id, 'event' => $s->event->title,
                    'organization' => $this->resource->organization($s->event), 'sponsor_name' => $s->sponsor_name,
                    'tier' => $s->tier->name, 'kind' => $s->kind, 'status' => $s->status,
                    'committed_amount' => $s->committed_amount, 'money_received' => $money,
                    'goods_value' => $s->kind === 'barang_jasa' ? $s->received_amount : 0,
                    'percent_of_event_funds' => $eventFunds[$s->event_id] > 0 ? round($money * 100 / $eventFunds[$s->event_id], 1) : null,
                ];
            }),
            'totals' => [
                'money_received' => (int) $rows->where('kind', 'dana')->sum('received_amount'),
                'goods_value' => (int) $rows->where('kind', 'barang_jasa')->sum('received_amount'),
            ],
        ]);
    }

    /** Ringkasan pemakaian dana event, tanpa rincian penerima. */
    private function usage(Event $event): array
    {
        $account = $event->cash()->first();
        $entries = $account ? LedgerEntry::query()->where('financial_account_id', $account->id)->get() : collect();
        $reversed = $entries->where('kind', 'pembalik')->groupBy('reverses_entry_id')->map->sum('amount');
        $net = fn (array $kinds, string $direction) => (int) $entries->whereIn('kind', $kinds)->where('direction', $direction)
            ->sum(fn (LedgerEntry $e) => $e->amount - (int) ($reversed[$e->id] ?? 0));

        return [
            'income' => $net(['pemasukan', 'pembayaran', 'transfer'], 'masuk'),
            'expense' => $net(['pengeluaran'], 'keluar'),
            'surplus_transferred' => (int) $entries->where('category', 'sisa_dana_event')->sum('amount'),
            'report_published' => OrgReport::query()->where('event_id', $event->id)->where('status', 'terbit')->exists(),
        ];
    }

    private function tierData(Request $request, string $presence): array
    {
        return $request->validate([
            'name' => [$presence, 'string', 'max:60'],
            'min_amount' => [$presence, 'integer', 'min:1', 'max:1000000000000'],
            'benefits' => [$presence, 'array', 'min:1', 'max:20'],
            'benefits.*' => ['required', 'string', 'max:200'],
            'quota' => [$presence, 'integer', 'min:1', 'max:1000'],
        ]);
    }

    private function allow(Request $request, Event $event, bool $allowed): void
    {
        abort_unless($allowed || $this->events->canView($request->user(), $event), 404);
        abort_unless($allowed, 403);
    }

    private function respond(Request $request, Sponsorship $sponsorship, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->resource->sponsorship($sponsorship, $request->user())], $status);
    }
}
