<?php

namespace App\Modules\Governance\Actions;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\Decision;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use App\Support\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class Decisions
{
    /** Keputusan yang dicatat sistem atau tangan. Panggil di dalam transaksi perubahannya. */
    public function store(User $actor, array $data): Decision
    {
        $decision = Decision::query()->create($data + [
            'decided_by' => $actor->id, 'decided_at' => now(), 'effective_from' => EffectivePermissions::today(),
        ]);
        AuditLog::record($actor, 'decision.recorded', $decision, $decision->organization_id);

        return $decision;
    }

    /** Catatan manual. Tidak mengubah status apa pun; penolakan ketua dan pencabutan mitra dicatat otomatis. */
    public function record(User $actor, Organization $issuer, array $data, ?UploadedFile $evidence): Decision
    {
        return DB::transaction(function () use ($actor, $issuer, $data, $evidence) {
            Organization::query()->lockForUpdate()->findOrFail($issuer->id);
            [$type, $id, $affected] = $this->subject($issuer, $data);
            // Kiriman ulang dalam beberapa menit bukan keputusan kedua.
            $same = Decision::query()->where('organization_id', $issuer->id)->where('type', $data['type'])
                ->where('subject_type', $type)->where('subject_id', $id)->where('basis', $data['basis'])
                ->where('decided_by', $actor->id)->where('decided_at', '>=', now()->subMinutes(10))->first();
            if ($same !== null) {
                return $same;
            }
            $file = $evidence ? PrivateFiles::store($evidence, 'decisions') : null;

            return $this->store($actor, [
                'type' => $data['type'], 'organization_id' => $issuer->id,
                'decider_level' => $issuer->type === OrganizationType::National ? 'nasional' : 'regional',
                'subject_type' => $type, 'subject_id' => $id, 'subject_label' => $data['subject_label'],
                'affected_user_id' => $affected, 'basis' => $data['basis'],
                'evidence_disk' => $file['disk'] ?? null, 'evidence_path' => $file['path'] ?? null,
                'effective_until' => $data['effective_until'] ?? null,
            ]);
        });
    }

    /** @return array{string, int, ?int} Subjek harus berada di wilayah penerbit. */
    private function subject(Organization $issuer, array $data): array
    {
        $within = fn (?Organization $o) => $o !== null && ($issuer->type === OrganizationType::National
            || $o->id === $issuer->id || $o->parent_id === $issuer->id);

        if (isset($data['member_number'])) {
            $member = MemberProfile::query()->whereRaw('upper(member_number) = upper(?)', [$data['member_number']])
                ->with('activeMembership.organization')->first();
            if ($member === null || ! ($issuer->type === OrganizationType::National || $within($member->activeMembership?->organization))) {
                throw new DomainError('invalid_subject', 'Anggota tidak ditemukan di wilayah ini.');
            }

            return [$member->getTable(), $member->id, $member->user_id];
        }

        $organization = Organization::query()->find($data['subject_organization_id'] ?? 0);
        if (! $within($organization)) {
            throw new DomainError('invalid_subject', 'Organisasi subjek tidak berada di wilayah ini.');
        }

        return [$organization->getTable(), $organization->id, null];
    }
}
