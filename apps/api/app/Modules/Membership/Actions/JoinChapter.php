<?php

namespace App\Modules\Membership\Actions;

use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\OrgMember;
use App\Modules\Organization\Models\Organization;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class JoinChapter
{
    use RecordsMembership;

    public function handle(MemberProfile $member, Organization $chapter, CarbonInterface $joinedAt): OrgMember
    {
        return DB::transaction(function () use ($member, $chapter, $joinedAt) {
            $member = $this->lock($member);
            $this->requireType($member, MemberType::ChapterMember);
            $this->requireOpenChapter($chapter);

            return $this->record($member, $chapter, $joinedAt);
        });
    }
}
