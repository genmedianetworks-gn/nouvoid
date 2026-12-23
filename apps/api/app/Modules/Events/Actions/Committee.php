<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventCommittee;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\MemberProfile;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class Committee
{
    public function add(User $user, Event $event, string $memberNumber, string $role, ?string $section): EventCommittee
    {
        $member = MemberProfile::query()->whereRaw('upper(member_number) = upper(?)', [$memberNumber])
            ->where('status', 'aktif')->first()
            ?? throw new DomainError('not_active_member', 'Tidak ada anggota aktif dengan nomor itu.');

        try {
            return DB::transaction(function () use ($user, $event, $member, $role, $section) {
                $row = EventCommittee::query()->create([
                    'event_id' => $event->id, 'member_profile_id' => $member->id, 'role' => $role,
                    'section_name' => $role === 'seksi' ? $section : null, 'added_by' => $user->id,
                ]);
                AuditLog::record($user, 'committee.added', $row, $event->organization_id);

                return $row;
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainError('committee_role_taken', 'Anggota ini sudah panitia, atau peran itu sudah ada pemegangnya.', 409);
        }
    }

    public function remove(User $user, Event $event, EventCommittee $row): void
    {
        DB::transaction(function () use ($user, $event, $row) {
            $row = EventCommittee::query()->lockForUpdate()->findOrFail($row->id);
            if ($row->removed_at !== null) {
                return;
            }
            $before = $row->attributesToArray();
            $row->update(['removed_at' => now(), 'removed_by' => $user->id]);
            AuditLog::record($user, 'committee.removed', $row, $event->organization_id, $before);
        });
    }
}
