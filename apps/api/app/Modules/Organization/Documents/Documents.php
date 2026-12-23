<?php

namespace App\Modules\Organization\Documents;

use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use App\Support\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class Documents
{
    public function create(User $actor, Organization $organization, array $data, UploadedFile $file): OrgDocument
    {
        return DB::transaction(function () use ($actor, $organization, $data, $file) {
            Organization::query()->lockForUpdate()->findOrFail($organization->id);
            // Kiriman ulang: draf dengan isi dan keterangan yang sama sudah ada.
            $same = OrgDocument::query()->where('organization_id', $organization->id)->where('status', 'draf')
                ->where($data)->where('sha256', hash_file('sha256', $file->getRealPath()))->first();
            if ($same !== null) {
                return $same;
            }
            $this->requireFreeAdartVersion($organization->id, $data['type'], $data['version']);
            $document = OrgDocument::query()->create($data + PrivateFiles::store($file, 'documents') + [
                'organization_id' => $organization->id, 'status' => 'draf', 'uploaded_by' => $actor->id,
            ]);
            AuditLog::record($actor, 'document.created', $document, $organization->id);

            return $document;
        });
    }

    public function update(User $actor, OrgDocument $document, array $data): OrgDocument
    {
        return DB::transaction(function () use ($actor, $document, $data) {
            $document = $this->lockDraft($document);
            $before = $document->attributesToArray();
            $document->fill($data);
            $this->requireFreeAdartVersion($document->organization_id, $document->type, $document->version, $document->id);
            if ($document->valid_until !== null && $document->valid_until->lt($document->issued_on)) {
                throw new DomainError('invalid_date', 'Masa berlaku mendahului tanggal terbit.');
            }
            $document->save();
            AuditLog::record($actor, 'document.updated', $document, $document->organization_id, $before);

            return $document;
        });
    }

    /** Memberlakukan draf; versi lama jenis pokok menjadi digantikan dalam transaksi yang sama. */
    public function publish(User $actor, OrgDocument $document): OrgDocument
    {
        return DB::transaction(function () use ($actor, $document) {
            // Baris organisasi mengantrekan dua penerbitan bersamaan.
            Organization::query()->lockForUpdate()->findOrFail($document->organization_id);
            $document = $this->lockDraft($document);

            $replaced = null;
            if (in_array($document->type, OrgDocument::SINGLE, true)) {
                $replaced = OrgDocument::query()->where('organization_id', $document->organization_id)
                    ->where('type', $document->type)->where('status', 'berlaku')->first();
                if ($replaced !== null) {
                    $before = $replaced->attributesToArray();
                    $replaced->update(['status' => 'digantikan']);
                    AuditLog::record($actor, 'document.superseded', $replaced, $replaced->organization_id, $before);
                }
            }

            $before = $document->attributesToArray();
            $document->update([
                'status' => 'berlaku', 'published_by' => $actor->id, 'published_at' => now(), 'replaces_id' => $replaced?->id,
            ]);
            AuditLog::record($actor, 'document.published', $document, $document->organization_id, $before);

            return $document;
        });
    }

    private function lockDraft(OrgDocument $document): OrgDocument
    {
        $document = OrgDocument::query()->lockForUpdate()->findOrFail($document->id);
        if ($document->status !== 'draf') {
            throw new DomainError('document_locked', 'Dokumen yang sudah berlaku tidak bisa diubah. Buat versi baru.', 409);
        }

        return $document;
    }

    private function requireFreeAdartVersion(int $organizationId, string $type, string $version, ?int $except = null): void
    {
        if ($type === 'ad_art' && OrgDocument::query()->where('organization_id', $organizationId)->where('type', 'ad_art')
            ->where('version', $version)->when($except, fn ($q) => $q->where('id', '!=', $except))->exists()) {
            throw new DomainError('version_taken', 'Versi AD/ART ini sudah ada.', 409);
        }
    }
}
