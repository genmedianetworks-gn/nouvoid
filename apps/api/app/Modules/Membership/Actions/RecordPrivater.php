<?php

namespace App\Modules\Membership\Actions;

use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\OrgMember;
use App\Modules\Organization\Models\Organization;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class RecordPrivater
{
    use RecordsMembership;

    public function handle(MemberProfile $member, CarbonInterface $joinedAt): OrgMember
    {
        return DB::transaction(function () use ($member, $joinedAt) {
            $member = $this->lock($member);
            $this->requireType($member, MemberType::Privater);

            return $this->record($member, Organization::national(), $joinedAt);
        });
    }
}
