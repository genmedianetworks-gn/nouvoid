<?php

namespace App\Modules\Events\Http;

use App\Models\User;
use App\Modules\Events\EventAccess;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\SponsorshipAccess;
use App\Modules\Governance\Http\GovernanceResource;
use App\Modules\Organization\Enums\OrganizationType;
use Carbon\CarbonInterface;

/** Bentuk jawaban event. Tombol yang boleh ditekan dihitung server, bukan client. */
class EventResource
{
    public function __construct(private readonly EventAccess $access) {}

    public static function time(?CarbonInterface $value): ?string
    {
        return $value?->copy()->setTimezone('Asia/Jakarta')->toIso8601String();
    }

    public function summary(Event $event): array
    {
        return [
            'id' => $event->id,
            'organization' => GovernanceResource::organization($event->organization),
            'type' => $event->type,
            'title' => $event->title,
            'location' => $event->location,
            'starts_at' => self::time($event->starts_at),
            'ends_at' => self::time($event->ends_at),
            'status' => $event->status,
            'mode' => $event->mode,
            'quota' => $event->quota,
            'seats_taken' => $event->seats_taken,
            'seats_left' => $event->quota === null ? null : $event->quota - $event->seats_taken,
        ];
    }

    public function detail(Event $event, ?User $user): array
    {
        $open = in_array($event->status, Event::OPEN, true);
        $data = $this->summary($event) + [
            'description' => $event->description,
            'cancel_reason' => $event->cancel_reason,
            'registration_open' => $open && $event->mode === 'gratis' && ($event->quota === null || $event->seats_taken < $event->quota),
        ];
        if ($user === null) {
            return $data;
        }

        $member = $user->memberProfile;
        $mine = $member === null ? null : EventRegistration::query()->where('event_id', $event->id)
            ->where('member_profile_id', $member->id)->where('status', '!=', 'batal')->first();
        $manage = $this->access->canManage($user, $event);
        $edit = $this->access->canEdit($user, $event);
        $treasurer = $this->access->isOrgTreasurer($user, $event);
        $hasCash = $event->cash()->exists();

        return $data + [
            'my_role' => $this->access->role($user, $event),
            'my_registration_id' => $mine?->id,
            'can_register' => $data['registration_open'] && $member !== null && $mine === null,
            'can_edit' => $edit && in_array($event->status, ['draf', 'dibuka', 'berjalan'], true),
            'can_open' => $manage && $event->status === 'draf',
            'can_start' => $edit && $event->status === 'dibuka',
            'can_finish' => $edit && $event->status === 'berjalan',
            'can_cancel' => $manage && in_array($event->status, ['draf', 'dibuka', 'berjalan'], true),
            'can_manage_committee' => $edit,
            'can_appoint_lead' => $manage,
            'can_budget' => $this->access->canBudget($user, $event),
            'can_attend' => $this->access->canAttend($user, $event),
            'can_view_cash' => $this->access->canViewCash($user, $event),
            'can_create_cash' => $treasurer && ! $hasCash,
            'can_submit_expense' => $hasCash && $this->access->canSubmitExpense($user, $event),
            'can_record_income' => $hasCash && $this->access->canHandleCash($user, $event),
            'can_compose_report' => $treasurer && in_array($event->status, ['selesai', 'dibatalkan', 'dilaporkan'], true),
            'can_change_mode' => ($event->mode === 'berbayar' ? $manage : $edit) && in_array($event->status, ['draf', 'dibuka'], true)
                && ! $event->registrations()->exists(),
            'mode_needs_approval' => $event->organization->type !== OrganizationType::National,
            'can_record_refund' => app(SponsorshipAccess::class)->canRefund($user, $event),
            'can_transfer_surplus' => $treasurer && $hasCash && $event->status === 'dilaporkan',
        ];
    }

    public function committee(Event $event): array
    {
        return $event->committee()->with('memberProfile')->get()->map(fn ($row) => [
            'id' => $row->id, 'role' => $row->role, 'section_name' => $row->section_name,
            'name' => $row->memberProfile->full_name, 'member_number' => $row->memberProfile->member_number,
        ])->all();
    }
}
