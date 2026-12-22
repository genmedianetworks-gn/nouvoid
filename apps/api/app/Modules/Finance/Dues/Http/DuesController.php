<?php

namespace App\Modules\Finance\Dues\Http;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Dues\Actions\GenerateDues;
use App\Modules\Finance\Dues\Actions\WaiveDue;
use App\Modules\Finance\Dues\DuesAccess;
use App\Modules\Finance\Dues\Models\Due;
use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Dues\Models\OrgSubscription;
use App\Modules\Finance\Dues\Models\RegionalDue;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Organization\Models\Organization;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Daftar, generate, dan pembebasan iuran. Cakupan selalu dari penugasan, bukan dari kiriman client. */
class DuesController extends Controller
{
    private const STATUSES = ['belum_bayar', 'lunas', 'menunggak', 'dibebaskan'];

    public function __construct(private readonly DuesAccess $access, private readonly DuesResource $resource) {}

    public function chapters(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'year' => ['sometimes', 'integer', 'between:2000,2200'],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'regional_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = OrgSubscription::query()
            ->when($filters['year'] ?? null, fn ($q, $year) => $q->where('period_year', $year))
            ->when($filters['regional_id'] ?? null, fn ($q, $id) => $q->whereHas('organization', fn ($o) => $o->where('parent_id', $id)));
        $this->access->scopeChapterDues($query, $request->user());

        return $this->list($request, $query, $filters['status'] ?? null);
    }

    public function regionals(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        // Satu baris per regional per bulan; tidak pernah dijumlahkan.
        $query = RegionalDue::query()->when($filters['month'] ?? null, fn ($q, $month) => $q->where('period_month', "{$month}-01"));
        $this->access->scopeRegionalDues($query, $request->user());

        return $this->list($request, $query, $filters['status'] ?? null);
    }

    public function renewals(Request $request, Organization $organization, EffectivePermissions $permissions): JsonResponse
    {
        abort_unless($permissions->allows($request->user(), Permission::ViewMembers, $organization), 403);
        $filters = $request->validate([
            'year' => ['sometimes', 'integer', 'between:2000,2200'],
            'status' => ['sometimes', Rule::in(['belum_bayar', 'lunas', 'kedaluwarsa'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $page = MembershipRenewal::query()->where('organization_id', $organization->id)->with('memberProfile')
            ->when($filters['year'] ?? null, fn ($q, $year) => $q->where('period_year', $year))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('period_year')->orderBy('id')->paginate(50);

        return $this->page($page, fn (MembershipRenewal $r) => $this->resource->renewal($r) + [
            'member_name' => $r->memberProfile->full_name,
            'member_number' => $r->memberProfile->member_number,
        ]);
    }

    public function generate(Request $request, GenerateDues $dues): JsonResponse
    {
        abort_unless($this->access->canManage($request->user()), 403);
        $type = $request->validate(['type' => ['required', Rule::in(GenerateDues::TYPES)]])['type'];
        $data = $request->validate([
            'period' => ['sometimes', 'string', $type === 'regional' ? 'date_format:Y-m' : 'date_format:Y'],
        ]);

        return response()->json(['data' => $dues->handle($type, $data['period'] ?? null, $request->user())]);
    }

    public function waiveChapter(Request $request, int $due, WaiveDue $waive): JsonResponse
    {
        return $this->waive($request, OrgSubscription::class, $due, $waive);
    }

    public function waiveRegional(Request $request, int $due, WaiveDue $waive): JsonResponse
    {
        return $this->waive($request, RegionalDue::class, $due, $waive);
    }

    /** @param  class-string<Due>  $model */
    private function waive(Request $request, string $model, int $id, WaiveDue $waive): JsonResponse
    {
        abort_unless($this->access->canManage($request->user()), 403);
        $due = $model::query()->findOrFail($id);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return response()->json(['data' => $this->resource->due($waive->handle($request->user(), $due, $reason)->refresh(), true)]);
    }

    private function list(Request $request, Builder $query, ?string $status): JsonResponse
    {
        $canManage = $this->access->canManage($request->user());
        $page = $query->when($status, fn ($q) => $q->where('status', $status))
            ->with(['organization', 'invoice'])->orderByDesc('due_at')->orderBy('id')->paginate(50);

        return $this->page($page, fn (Due $due) => $this->resource->due($due, $canManage), ['can_generate' => $canManage]);
    }

    private function page(LengthAwarePaginator $page, callable $shape, array $meta = []): JsonResponse
    {
        return response()->json([
            'data' => collect($page->items())->map($shape),
            'meta' => $meta + ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }
}
