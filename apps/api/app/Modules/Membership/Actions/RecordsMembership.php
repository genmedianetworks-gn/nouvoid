<?php

namespace App\Modules\Membership\Actions;

use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\OrgMember;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Carbon\CarbonInterface;

trait RecordsMembership
{
    /** Kunci baris profil agar dua permintaan tidak mengubah keanggotaan bersamaan. */
    private function lock(MemberProfile $member): MemberProfile
    {
        return MemberProfile::query()->lockForUpdate()->findOrFail($member->id);
    }

    private function requireType(MemberProfile $member, MemberType $type): void
    {
        if ($member->type !== $type) {
            throw new DomainError('member_type_mismatch', 'Jenis anggota tidak sesuai.');
        }
    }

    private function requireOpenChapter(Organization $chapter): void
    {
        $chapter->refresh();

        if ($chapter->type !== OrganizationType::Chapter) {
            throw new DomainError('not_a_chapter', 'Organisasi tujuan bukan chapter.');
        }

        if (! in_array($chapter->status, [OrganizationStatus::Active, OrganizationStatus::Arrears], true)) {
            throw new DomainError('chapter_not_open', 'Chapter tujuan sedang tidak menerima anggota.');
        }
    }

    private function record(MemberProfile $member, Organization $organization, CarbonInterface $joinedAt): OrgMember
    {
        if ($member->activeMembership()->exists()) {
            throw new DomainError('already_has_membership', 'Anggota masih tercatat aktif.', 409);
        }

        return $member->memberships()->create([
            'organization_id' => $organization->id,
            'organization_type' => $organization->type->value,
            'joined_at' => $joinedAt->toDateString(),
            'status' => 'aktif',
        ]);
    }
}
