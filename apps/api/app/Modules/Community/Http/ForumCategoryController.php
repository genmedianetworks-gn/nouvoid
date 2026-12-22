<?php

namespace App\Modules\Community\Http;

use App\Http\Controllers\Controller;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ForumCategoryController extends Controller
{
    public function __construct(private readonly ForumAccess $access, private readonly EffectivePermissions $permissions) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $member = $this->access->member($user);
        $categories = $this->access->readableCategories($user)->where('status', 'aktif')
            ->orderBy('organization_id')->orderBy('sort_order')->orderBy('id')->get();

        return response()->json(['data' => $categories->map(fn (ForumCategory $c) => $this->shape($c) + [
            'can_post' => $this->access->canPost($member, $c),
            'can_manage' => $this->permissions->allows($user, Permission::ManageForumCategories, $c->organization),
        ])]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->requireManager($request, $organization);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
            'visibility' => ['sometimes', Rule::in(array_keys(ForumCategory::OPENNESS))],
            'confirm_public' => ['sometimes', 'boolean'],
        ]);
        $visibility = $data['visibility'] ?? 'anggota';

        if ($organization->type === OrganizationType::Regional
            || ($visibility === 'publik' && $organization->type !== OrganizationType::National)
            || ($visibility === 'chapter' && $organization->type !== OrganizationType::Chapter)) {
            throw new DomainError('invalid_visibility', 'Kategori atau visibilitas itu tidak berlaku untuk organisasi ini.');
        }
        if ($visibility === 'publik' && ! ($data['confirm_public'] ?? false)) {
            throw new DomainError('public_confirmation_required', 'Kategori publik bisa dibaca siapa saja. Konfirmasi dulu.');
        }

        $category = DB::transaction(function () use ($request, $organization, $data, $visibility) {
            $category = ForumCategory::query()->create([
                'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
                'name' => $data['name'], 'sort_order' => $data['sort_order'] ?? 0, 'visibility' => $visibility,
                'created_by' => $request->user()->id,
            ]);
            AuditLog::record($request->user(), 'forum_category.created', $category, $organization->id);

            return $category;
        });

        return response()->json(['data' => $this->shape($category->refresh())], 201);
    }

    public function update(Request $request, ForumCategory $forumCategory): JsonResponse
    {
        $this->requireManager($request, $forumCategory->organization);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'sort_order' => ['sometimes', 'integer', 'between:0,9999'],
            'visibility' => ['sometimes', Rule::in(array_keys(ForumCategory::OPENNESS))],
            'status' => ['sometimes', Rule::in(['aktif', 'arsip'])],
        ]);

        DB::transaction(function () use ($request, $forumCategory, $data) {
            $category = ForumCategory::query()->lockForUpdate()->findOrFail($forumCategory->id);
            // Tulisan lama dibuat untuk pembaca yang lebih sempit, jadi tidak boleh dibuka belakangan.
            if (isset($data['visibility']) && ForumCategory::OPENNESS[$data['visibility']] > ForumCategory::OPENNESS[$category->visibility]) {
                throw new DomainError('visibility_cannot_widen', 'Visibilitas hanya bisa dipersempit. Buat kategori baru.');
            }
            if (($data['visibility'] ?? null) === 'chapter' && $category->organization_type !== 'chapter') {
                throw new DomainError('invalid_visibility', 'Visibilitas itu hanya untuk kategori chapter.');
            }
            $before = $category->attributesToArray();
            $category->update($data);
            AuditLog::record($request->user(), 'forum_category.updated', $category, $category->organization_id, $before);
        });

        return response()->json(['data' => $this->shape($forumCategory->refresh())]);
    }

    private function requireManager(Request $request, Organization $organization): void
    {
        abort_unless($this->permissions->allows($request->user(), Permission::ManageForumCategories, $organization), 403);
    }

    private function shape(ForumCategory $category): array
    {
        return [
            'id' => $category->id, 'name' => $category->name, 'sort_order' => $category->sort_order,
            'visibility' => $category->visibility, 'status' => $category->status,
            'organization' => ['id' => $category->organization_id, 'name' => $category->organization->name, 'type' => $category->organization_type],
        ];
    }
}
