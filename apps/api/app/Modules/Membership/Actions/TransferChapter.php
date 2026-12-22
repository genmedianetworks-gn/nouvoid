<?php

namespace App\Modules\Membership\Actions;

use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\OrgMember;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Menutup baris lama dan membuat baris baru, sehingga riwayat tetap ada. */
class TransferChapter
{
    use RecordsMembership;

    public function handle(MemberProfile $member, Organization $chapter, CarbonInterface $movedAt): OrgMember
    {
        return DB::transaction(function () use ($member, $chapter, $movedAt) {
            $member = $this->lock($member);
            $this->requireType($member, MemberType::ChapterMember);
            $this->requireOpenChapter($chapter);

            $current = $member->activeMembership()->first()
                ?? throw new DomainError('no_active_membership', 'Anggota belum tercatat di chapter.');

            if ($current->organization_id === $chapter->id) {
                throw new DomainError('same_chapter', 'Anggota sudah berada di chapter itu.');
            }

            if ($movedAt->toDateString() < $current->joined_at->toDateString()) {
                throw new DomainError('invalid_date', 'Tanggal pindah mendahului tanggal masuk.');
            }

            $current->update(['left_at' => $movedAt->toDateString(), 'status' => 'keluar']);

            return $this->record($member, $chapter, $movedAt);
        });
    }
}
