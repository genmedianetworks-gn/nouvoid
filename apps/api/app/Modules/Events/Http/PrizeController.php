<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Modules\Events\Actions\PrizeDraws;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPrize;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\PrizeDraw;
use App\Modules\Events\Names;
use App\Modules\Finance\Http\ReadsIdempotencyKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PrizeController extends Controller
{
    use ReadsIdempotencyKey;

    public function __construct(private readonly EventAccess $events, private readonly PrizeDraws $draws) {}

    /** Daftar hadiah dan pemenang. Nama lengkap hanya untuk pengurus dan panitia. */
    public function index(Request $request, Event $event): JsonResponse
    {
        $user = $request->user('sanctum');
        abort_unless($this->events->canView($user, $event), 404);
        $full = $this->events->canViewFullReport($user, $event);
        $manage = $user !== null && $this->events->canEdit($user, $event);
        $prizes = EventPrize::query()->where('event_id', $event->id)->with(['draws.winner', 'sponsorship'])->orderBy('id')->get();

        return response()->json([
            'data' => $prizes->map(fn (EventPrize $prize) => $this->prize($prize, $full, $manage)),
            'can_manage' => $manage,
            'can_draw' => $manage && $event->status === 'berjalan',
            'eligible_count' => $manage && $event->status === 'berjalan' ? count($this->draws->eligible($event, $user)) : null,
        ]);
    }

    public function store(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $prize = $this->draws->save($request->user(), $event, null, $this->data($request, 'required'));

        return response()->json(['data' => $this->prize($prize, true, true)], 201);
    }

    public function update(Request $request, EventPrize $prize): JsonResponse
    {
        $this->allow($request, $prize->event, $this->events->canEdit($request->user(), $prize->event));
        $prize = $this->draws->save($request->user(), $prize->event, $prize, $this->data($request, 'sometimes'));

        return response()->json(['data' => $this->prize($prize, true, true)]);
    }

    public function destroy(Request $request, EventPrize $prize): JsonResponse
    {
        $this->allow($request, $prize->event, $this->events->canEdit($request->user(), $prize->event));
        $this->draws->delete($request->user(), $prize);

        return response()->json(null, 204);
    }

    public function void(Request $request, EventPrize $prize): JsonResponse
    {
        $this->allow($request, $prize->event, $this->events->canEdit($request->user(), $prize->event));
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => $this->prize($this->draws->void($request->user(), $prize, $data['reason']), true, true)]);
    }

    public function draw(Request $request, EventPrize $prize): JsonResponse
    {
        $this->allow($request, $prize->event, $this->events->canEdit($request->user(), $prize->event));
        $data = $request->validate(['unit_no' => ['nullable', 'integer', 'min:1'], 'registration_id' => ['nullable', 'integer']]);
        $draw = $this->draws->draw($request->user(), $prize, isset($data['unit_no']) ? (int) $data['unit_no'] : null,
            isset($data['registration_id']) ? (int) $data['registration_id'] : null, $this->idempotencyKey($request));

        return response()->json(['data' => $this->drawData($draw, true)], $draw->wasRecentlyCreated ? 201 : 200);
    }

    public function received(Request $request, PrizeDraw $draw): JsonResponse
    {
        $event = $draw->prize->event;
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));

        return response()->json(['data' => $this->drawData($this->draws->received($request->user(), $draw), true)]);
    }

    public function redraw(Request $request, PrizeDraw $draw): JsonResponse
    {
        $event = $draw->prize->event;
        $this->allow($request, $event, $this->events->canEdit($request->user(), $event));
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'registration_id' => ['nullable', 'integer']]);
        $next = $this->draws->redraw($request->user(), $draw, $data['reason'],
            isset($data['registration_id']) ? (int) $data['registration_id'] : null, $this->idempotencyKey($request));

        return response()->json(['data' => $this->drawData($next, true)], $next->wasRecentlyCreated ? 201 : 200);
    }

    /** Riwayat lengkap: daftar yang berhak saat itu, pengundi, waktu, dan seed. */
    public function history(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->events->isInsider($request->user(), $event));
        $draws = PrizeDraw::query()->where('event_id', $event->id)->with(['prize', 'winner'])->orderBy('id')->get();
        $people = EventRegistration::query()->whereIn('id', $draws->flatMap(fn (PrizeDraw $d) => $d->eligible_ids))->get()->keyBy('id');

        return response()->json(['data' => $draws->map(fn (PrizeDraw $draw) => $this->drawData($draw, true) + [
            'seed' => $draw->seed,
            'eligible' => array_map(fn (int $id) => ['registration_id' => $id, 'name' => Names::of($people[$id], true)], $draw->eligible_ids),
        ])]);
    }

    private function prize(EventPrize $prize, bool $full, bool $manage): array
    {
        $data = [
            'id' => $prize->id, 'name' => $prize->name, 'quantity' => $prize->quantity, 'source' => $prize->source,
            'source_name' => $prize->source === 'sponsor' ? $prize->sponsorship?->sponsor_name
                : ($prize->donor_name === null || $full ? $prize->donor_name : Names::mask($prize->donor_name)),
            'estimated_value' => $prize->estimated_value, 'draw_method' => $prize->draw_method, 'status' => $prize->status,
            'winners' => $prize->draws->where('outcome', '!=', 'tidak_hadir')->values()->map(fn (PrizeDraw $draw) => [
                'draw_id' => $manage ? $draw->id : null, 'unit_no' => $draw->unit_no, 'outcome' => $draw->outcome,
                'name' => Names::of($draw->winner, $full),
            ])->all(),
        ];

        return $manage ? $data + [
            'sponsorship_id' => $prize->sponsorship_id, 'expense_id' => $prize->expense_id,
            'donor_name' => $prize->donor_name, 'void_reason' => $prize->void_reason,
        ] : $data;
    }

    private function drawData(PrizeDraw $draw, bool $full): array
    {
        return [
            'id' => $draw->id, 'prize_id' => $draw->prize_id, 'prize' => $draw->prize->name, 'unit_no' => $draw->unit_no,
            'attempt' => $draw->attempt, 'method' => $draw->method, 'outcome' => $draw->outcome ?? 'menunggu',
            'eligible_count' => $draw->eligible_count, 'drawn_by' => $draw->drawn_by, 'drawn_at' => EventResource::time($draw->drawn_at),
            'redraw_reason' => $draw->redraw_reason,
            'winner' => ['registration_id' => $draw->winner_registration_id, 'name' => Names::of($draw->winner, $full)],
        ];
    }

    private function data(Request $request, string $presence): array
    {
        return $request->validate([
            'name' => [$presence, 'string', 'max:120'],
            'quantity' => [$presence, 'integer', 'min:1', 'max:1000'],
            'source' => [$presence, Rule::in(['sponsor', 'panitia', 'sumbangan'])],
            'draw_method' => [$presence, Rule::in(['aplikasi', 'manual'])],
            'sponsorship_id' => ['nullable', 'integer'],
            'expense_id' => ['nullable', 'integer'],
            'donor_name' => ['nullable', 'string', 'max:120'],
            'estimated_value' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
        ]);
    }

    private function allow(Request $request, Event $event, bool $allowed): void
    {
        abort_unless($allowed || $this->events->canView($request->user(), $event), 404);
        abort_unless($allowed, 403);
    }
}
