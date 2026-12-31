<?php

namespace App\Modules\Events\Http;

use App\Http\Controllers\Controller;
use App\Modules\Events\Actions\Committee;
use App\Modules\Events\Actions\EventLifecycle;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventBudgetLine;
use App\Modules\Events\Models\EventCommittee;
use App\Modules\Events\ReportBuilder;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EventController extends Controller
{
    public function __construct(private readonly EventAccess $access, private readonly EventResource $resource) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'organization_id' => ['sometimes', 'integer'],
            'type' => ['sometimes', Rule::in(Event::TYPES)],
            'status' => ['sometimes', Rule::in(array_diff(Event::STATUSES, ['draf']))],
            'when' => ['sometimes', 'in:akan_datang,lampau'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        return $this->page(Event::query()->where('status', '!=', 'draf')
            ->whereHas('organization', fn ($q) => $q->publiclyVisible())
            ->when($filters['organization_id'] ?? null, fn ($q, $id) => $q->where('organization_id', $id))
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['when'] ?? null, fn ($q, $when) => $q->where('ends_at', $when === 'lampau' ? '<' : '>=', now()))
            ->orderBy('starts_at', ($filters['when'] ?? null) === 'akan_datang' ? 'asc' : 'desc')->orderByDesc('id'));
    }

    /** Termasuk draf: event organisasi yang saya urus dan event tempat saya menjadi panitia. */
    public function managed(Request $request, EffectivePermissions $permissions): JsonResponse
    {
        $user = $request->user();
        $grants = $permissions->grants($user)->filter(fn (array $grant) => $grant['permissions']
            ->contains(fn ($row) => in_array($row->permission, ['events.manage', 'cash.record'], true)));
        $organizations = $grants->map(fn (array $grant) => $grant['assignment']->organization_id)->unique()->values();

        return $this->page(Event::query()->where(fn (Builder $q) => $q->whereIn('organization_id', $organizations)
            ->orWhereHas('committee', fn ($c) => $c->whereHas('memberProfile', fn ($m) => $m->where('user_id', $user->id))))
            ->orderByDesc('starts_at')->orderByDesc('id'), [
                'can_create_for' => $permissions->grants($user)
                    ->map(fn (array $grant) => $grant['assignment']->organization)->unique('id')
                    ->filter(fn (Organization $o) => $this->access->canCreate($user, $o))
                    ->map(fn (Organization $o) => ['id' => $o->id, 'name' => $o->name, 'type' => $o->type->value])->values(),
            ]);
    }

    public function show(Request $request, Event $event): JsonResponse
    {
        $user = $request->user('sanctum');
        abort_unless($this->access->canView($user, $event), 404);

        return response()->json(['data' => $this->resource->detail($event, $user)]);
    }

    public function store(Request $request, Organization $organization, EventLifecycle $lifecycle): JsonResponse
    {
        abort_unless($this->access->canCreate($request->user(), $organization), 403);
        $event = $lifecycle->create($request->user(), $organization, $this->fields($request, required: true));

        return response()->json(['data' => $this->resource->detail($event, $request->user())], 201);
    }

    public function update(Request $request, Event $event, EventLifecycle $lifecycle): JsonResponse
    {
        $this->allow($request, $event, $this->access->canEdit($request->user(), $event));
        $event = $lifecycle->update($request->user(), $event, $this->fields($request, required: false));

        return response()->json(['data' => $this->resource->detail($event, $request->user())]);
    }

    public function open(Request $request, Event $event, EventLifecycle $lifecycle): JsonResponse
    {
        return $this->move($request, $event, $lifecycle, 'dibuka', $this->access->canManage($request->user(), $event));
    }

    public function start(Request $request, Event $event, EventLifecycle $lifecycle): JsonResponse
    {
        return $this->move($request, $event, $lifecycle, 'berjalan', $this->access->canEdit($request->user(), $event));
    }

    public function finish(Request $request, Event $event, EventLifecycle $lifecycle): JsonResponse
    {
        return $this->move($request, $event, $lifecycle, 'selesai', $this->access->canEdit($request->user(), $event));
    }

    public function cancel(Request $request, Event $event, EventLifecycle $lifecycle): JsonResponse
    {
        return $this->move($request, $event, $lifecycle, 'dibatalkan', $this->access->canManage($request->user(), $event));
    }

    public function committee(Request $request, Event $event): JsonResponse
    {
        $this->allow($request, $event, $this->access->isInsider($request->user(), $event));

        return response()->json(['data' => $this->resource->committee($event)]);
    }

    public function addCommittee(Request $request, Event $event, Committee $committee): JsonResponse
    {
        $data = $request->validate([
            'member_number' => ['required', 'string', 'max:32'],
            'role' => ['required', 'in:ketua_panitia,bendahara,seksi'],
            'section_name' => ['nullable', 'string', 'max:100'],
        ]);
        $this->allow($request, $event, $this->access->canAppoint($request->user(), $event, $data['role']));
        $committee->add($request->user(), $event, $data['member_number'], $data['role'], $data['section_name'] ?? null);

        return response()->json(['data' => $this->resource->committee($event)], 201);
    }

    public function removeCommittee(Request $request, Event $event, EventCommittee $committee, Committee $action): JsonResponse
    {
        abort_unless($committee->event_id === $event->id, 404);
        $this->allow($request, $event, $this->access->canAppoint($request->user(), $event, $committee->role));
        $action->remove($request->user(), $event, $committee);

        return response()->json(null, 204);
    }

    public function budget(Request $request, Event $event, ReportBuilder $builder): JsonResponse
    {
        $this->allow($request, $event, $this->access->isInsider($request->user(), $event)
            || $this->access->canViewCash($request->user(), $event));

        return response()->json(['data' => $builder->budget($event)]);
    }

    public function addBudget(Request $request, Event $event, ReportBuilder $builder): JsonResponse
    {
        $this->allow($request, $event, $this->access->canBudget($request->user(), $event));
        $data = $request->validate($this->budgetRules());
        DB::transaction(function () use ($request, $event, $data) {
            $line = $event->budgetLines()->create($data);
            AuditLog::record($request->user(), 'budget.added', $line, $event->organization_id);
        });

        return response()->json(['data' => $builder->budget($event)], 201);
    }

    public function updateBudget(Request $request, EventBudgetLine $budgetLine, ReportBuilder $builder): JsonResponse
    {
        $event = Event::query()->findOrFail($budgetLine->event_id);
        $this->allow($request, $event, $this->access->canBudget($request->user(), $event));
        $data = $request->validate($this->budgetRules('sometimes'));
        DB::transaction(function () use ($request, $event, $budgetLine, $data) {
            $before = $budgetLine->attributesToArray();
            $budgetLine->update($data);
            AuditLog::record($request->user(), 'budget.updated', $budgetLine, $event->organization_id, $before);
        });

        return response()->json(['data' => $builder->budget($event)]);
    }

    public function removeBudget(Request $request, EventBudgetLine $budgetLine): JsonResponse
    {
        $event = Event::query()->findOrFail($budgetLine->event_id);
        $this->allow($request, $event, $this->access->canBudget($request->user(), $event));
        DB::transaction(function () use ($request, $event, $budgetLine) {
            AuditLog::record($request->user(), 'budget.removed', $budgetLine, $event->organization_id);
            $budgetLine->delete();
        });

        return response()->json(null, 204);
    }

    private function budgetRules(string $presence = 'required'): array
    {
        return [
            'category' => [$presence, 'string', 'max:60'],
            'planned_amount' => [$presence, 'integer', 'min:0', 'max:1000000000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function fields(Request $request, bool $required): array
    {
        $must = $required ? 'required' : 'sometimes';
        $data = $request->validate([
            'type' => [$must, Rule::in(Event::TYPES)],
            'title' => [$must, 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => [$must, 'string', 'max:200'],
            'starts_at' => [$must, 'date'],
            'ends_at' => [$must, 'date'],
            'quota' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Carbon::parse($data[$field], 'Asia/Jakarta')->utc();
            }
        }

        return $data;
    }

    private function move(Request $request, Event $event, EventLifecycle $lifecycle, string $to, bool $allowed): JsonResponse
    {
        $this->allow($request, $event, $allowed);
        $reason = $to === 'dibatalkan' ? $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'] : null;
        $event = $lifecycle->move($request->user(), $event, $to, $reason);

        return response()->json(['data' => $this->resource->detail($event, $request->user())]);
    }

    /** Yang tidak boleh dilihat dijawab 404; yang boleh dilihat tapi tidak boleh bertindak 403. */
    private function allow(Request $request, Event $event, bool $allowed): void
    {
        abort_unless($this->access->canView($request->user(), $event), 404);
        abort_unless($allowed, 403);
    }

    private function page(Builder $query, array $extra = []): JsonResponse
    {
        $page = $query->with('organization')->paginate(20);

        return response()->json($extra + [
            'data' => collect($page->items())->map(fn (Event $event) => $this->resource->summary($event)),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }
}
