<?php

namespace App\Modules\Organization\Http;

use App\Http\Controllers\Controller;
use App\Modules\Governance\Http\GovernanceResource;
use App\Modules\Organization\Documents\DocumentAccess;
use App\Modules\Organization\Documents\Documents;
use App\Modules\Organization\Documents\OrgDocument;
use App\Modules\Organization\Models\Organization;
use App\Support\PrivateFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DocumentController extends Controller
{
    public function __construct(private readonly Documents $documents, private readonly DocumentAccess $access) {}

    /** Dipakai rute publik dan rute organisasi: isinya selalu dibatasi menurut siapa yang meminta. */
    public function index(Request $request, ?Organization $organization = null): JsonResponse
    {
        $user = $request->user('sanctum');
        $filters = $request->validate([
            'organization_id' => ['sometimes', 'integer'], 'type' => ['sometimes', Rule::in(OrgDocument::TYPES)],
        ]);
        $id = $organization?->id ?? $filters['organization_id'] ?? null;
        $documents = $this->access->restrict(OrgDocument::query(), $user)
            ->when($id, fn ($q) => $q->where('organization_id', $id))
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->with('organization')->orderByDesc('issued_on')->orderByDesc('id')->limit(100)->get();

        return response()->json([
            'data' => $documents->map(fn (OrgDocument $d) => $this->shape($request, $d)),
            'meta' => ['can_manage' => $organization !== null && $user !== null && $this->access->canManage($user, $organization)],
        ]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        abort_unless($this->access->canManage($request->user(), $organization), 403);
        $data = $request->validate($this->rules('required') + [
            'type' => ['required', Rule::in(OrgDocument::TYPES)],
            'file' => ['required', 'file', 'max:'.PrivateFiles::MAX_KB],
        ]);
        unset($data['file']);

        $document = $this->documents->create($request->user(), $organization, $data, $request->file('file'));

        return response()->json(['data' => $this->shape($request, $document)], 201);
    }

    public function update(Request $request, OrgDocument $document): JsonResponse
    {
        $this->requireManage($request, $document);
        $data = $request->validate($this->rules('sometimes'));

        return response()->json(['data' => $this->shape($request, $this->documents->update($request->user(), $document, $data))]);
    }

    public function publish(Request $request, OrgDocument $document): JsonResponse
    {
        $this->requireManage($request, $document);

        return response()->json(['data' => $this->shape($request, $this->documents->publish($request->user(), $document))]);
    }

    public function url(Request $request, OrgDocument $document): JsonResponse
    {
        abort_unless($this->access->canView($request->user('sanctum'), $document), 404);

        return response()->json(['data' => PrivateFiles::temporaryUrl($document->disk, $document->path)]);
    }

    /** Yang tidak boleh melihat dijawab 404; yang melihat tetapi bukan pengelola 403. */
    private function requireManage(Request $request, OrgDocument $document): void
    {
        abort_unless($this->access->canView($request->user(), $document), 404);
        abort_unless($this->access->canManage($request->user(), $document->organization), 403);
    }

    private function rules(string $presence): array
    {
        return [
            'title' => [$presence, 'string', 'max:200'],
            'version' => [$presence, 'string', 'max:20'],
            'number' => ['nullable', 'string', 'max:100'],
            'issued_on' => [$presence, 'date_format:Y-m-d'],
            'valid_until' => array_merge(['nullable', 'date_format:Y-m-d'], $presence === 'required' ? ['after_or_equal:issued_on'] : []),
            'visibility' => [$presence, Rule::in(OrgDocument::VISIBILITIES)],
        ];
    }

    private function shape(Request $request, OrgDocument $document): array
    {
        $document->loadMissing('organization');
        $user = $request->user('sanctum');
        $manage = $user !== null && $this->access->canManage($user, $document->organization);

        return [
            'id' => $document->id, 'type' => $document->type, 'title' => $document->title, 'version' => $document->version,
            'number' => $document->number, 'issued_on' => $document->issued_on->toDateString(),
            'valid_until' => $document->valid_until?->toDateString(), 'visibility' => $document->visibility,
            'status' => $document->status, 'mime' => $document->mime, 'size_bytes' => $document->size_bytes,
            'organization' => GovernanceResource::organization($document->organization),
            'can_edit' => $manage && $document->status === 'draf',
            'can_publish' => $manage && $document->status === 'draf',
        ];
    }
}
