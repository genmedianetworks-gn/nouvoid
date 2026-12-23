<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPaidRequest;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\TicketType;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Enums\OrganizationType;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Pengajuan event berbayar, persetujuan organisasi di atasnya, dan jenis tiket. */
class PaidEvents
{
    /** Event nasional tidak butuh persetujuan; lainnya harus disetujui organisasi di atasnya. */
    public function approved(Event $event): bool
    {
        return $event->mode === 'berbayar' && ($event->organization->type === OrganizationType::National
            || EventPaidRequest::query()->where('event_id', $event->id)->where('status', 'disetujui')->exists());
    }

    public function submit(User $user, Event $event, string $reason, string $plan): EventPaidRequest
    {
        return DB::transaction(function () use ($user, $event, $reason, $plan) {
            $event = $this->changeable($event);
            if ($event->organization->type === OrganizationType::National) {
                throw new DomainError('approval_not_needed', 'Event pusat tidak perlu persetujuan.', 409);
            }
            if (EventPaidRequest::query()->where('event_id', $event->id)->whereIn('status', ['diajukan', 'disetujui'])->exists()) {
                throw new DomainError('request_pending', 'Event ini sudah punya pengajuan.', 409);
            }
            $this->setEventMode($user, $event, 'berbayar');
            $request = EventPaidRequest::query()->create([
                'event_id' => $event->id, 'requested_by' => $user->id, 'reason' => $reason, 'ticket_plan' => $plan,
            ])->refresh();
            AuditLog::record($user, 'paid_request.submitted', $request, $event->organization_id);

            return $request;
        });
    }

    public function decide(User $user, EventPaidRequest $request, bool $approve, ?string $note): EventPaidRequest
    {
        return DB::transaction(function () use ($user, $request, $approve, $note) {
            $event = Event::query()->lockForUpdate()->findOrFail($request->event_id);
            $request = EventPaidRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== 'diajukan') {
                throw new DomainError('already_decided', 'Pengajuan ini sudah diputuskan.', 409);
            }
            if ($request->requested_by === $user->id) {
                throw new DomainError('self_approval', 'Pengajuan sendiri harus diputuskan orang lain.', 403);
            }
            $before = $request->attributesToArray();
            $request->update([
                'status' => $approve ? 'disetujui' : 'ditolak', 'decided_by' => $user->id,
                'decided_at' => now(), 'decision_note' => $note,
            ]);
            AuditLog::record($user, $approve ? 'paid_request.approved' : 'paid_request.rejected', $request, $event->organization_id, $before);
            if (! $approve) {
                $this->setEventMode($user, $event, 'gratis');
            }

            return $request;
        });
    }

    public function withdraw(User $user, EventPaidRequest $request): EventPaidRequest
    {
        return DB::transaction(function () use ($user, $request) {
            $event = Event::query()->lockForUpdate()->findOrFail($request->event_id);
            $request = EventPaidRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== 'diajukan') {
                throw new DomainError('already_decided', 'Pengajuan ini sudah diputuskan.', 409);
            }
            $before = $request->attributesToArray();
            $request->update(['status' => 'ditarik']);
            AuditLog::record($user, 'paid_request.withdrawn', $request, $event->organization_id, $before);
            $this->setEventMode($user, $event, 'gratis');

            return $request;
        });
    }

    /** Pusat mengubah mode langsung; penyelenggara lain hanya boleh kembali ke gratis. */
    public function changeMode(User $user, Event $event, string $mode): Event
    {
        return DB::transaction(function () use ($user, $event, $mode) {
            $event = $this->changeable($event);
            if ($mode === 'berbayar' && $event->organization->type !== OrganizationType::National) {
                throw new DomainError('approval_required', 'Ajukan event berbayar ke organisasi di atas Anda.', 409);
            }
            if ($mode === 'gratis') {
                EventPaidRequest::query()->where('event_id', $event->id)->whereIn('status', ['diajukan', 'disetujui'])
                    ->update(['status' => 'ditarik', 'updated_at' => now()]);
            }
            $this->setEventMode($user, $event, $mode);

            return $event;
        });
    }

    public function saveType(User $user, Event $event, ?TicketType $type, array $data): TicketType
    {
        return DB::transaction(function () use ($user, $event, $type, $data) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->mode !== 'berbayar') {
                throw new DomainError('paid_not_approved', 'Event ini belum berbayar.', 409);
            }
            $type = $type === null ? new TicketType(['event_id' => $event->id])
                : TicketType::query()->lockForUpdate()->findOrFail($type->id);
            $before = $type->exists ? $type->attributesToArray() : null;
            $sold = $type->exists && EventRegistration::query()->where('ticket_type_id', $type->id)->exists();
            $type->fill($data);
            if ($sold && $type->isDirty('price')) {
                throw new DomainError('price_locked', 'Harga tidak bisa diubah setelah ada pembeli.', 409);
            }
            if ($type->quota < (int) $type->seats_taken) {
                throw new DomainError('quota_below_taken', 'Kuota tidak boleh di bawah jumlah yang sudah dipesan.', 409);
            }
            if ($type->sales_end_at <= $type->sales_start_at) {
                throw new DomainError('invalid_schedule', 'Masa jual harus berakhir sesudah dimulai.');
            }
            $type->save();
            AuditLog::record($user, $before === null ? 'ticket_type.created' : 'ticket_type.updated', $type, $event->organization_id, $before);

            return $type->refresh();
        });
    }

    public function setSales(User $user, TicketType $type, string $status): TicketType
    {
        return DB::transaction(function () use ($user, $type, $status) {
            $event = Event::query()->lockForUpdate()->findOrFail($type->event_id);
            $type = TicketType::query()->lockForUpdate()->findOrFail($type->id);
            if ($status === 'dibuka') {
                if (! $this->approved($event)) {
                    throw new DomainError('paid_not_approved', 'Event berbayar ini belum disetujui.', 409);
                }
                if (! in_array($event->status, Event::OPEN, true)) {
                    throw new DomainError('event_not_open', 'Buka eventnya dulu.', 409);
                }
                if (! $event->cash()->where('status', 'aktif')->exists()) {
                    throw new DomainError('account_not_set', 'Kas event belum dibuat.', 409);
                }
                if ($type->bundleItems()->exists() && ! app(Packages::class)->isOpen($event)) {
                    throw new DomainError('package_closed', 'Isi batas pesan paket yang belum lewat.', 409);
                }
            }
            $before = $type->attributesToArray();
            $type->update(['status' => $status]);
            AuditLog::record($user, $status === 'dibuka' ? 'ticket_type.opened' : 'ticket_type.closed', $type, $event->organization_id, $before);

            return $type;
        });
    }

    private function changeable(Event $event): Event
    {
        $event = Event::query()->lockForUpdate()->findOrFail($event->id);
        if (! in_array($event->status, ['draf', 'dibuka'], true)) {
            throw new DomainError('invalid_transition', 'Mode event hanya bisa diubah sebelum event berjalan.', 409);
        }
        if (EventRegistration::query()->where('event_id', $event->id)->exists()) {
            throw new DomainError('event_has_registrations', 'Mode tidak bisa diubah setelah ada pendaftar.', 409);
        }

        return $event;
    }

    private function setEventMode(User $user, Event $event, string $mode): void
    {
        if ($event->mode === $mode) {
            return;
        }
        if ($mode === 'gratis') {
            // Event gratis tidak punya jenis tiket.
            TicketType::query()->where('event_id', $event->id)->delete();
        }
        $before = $event->attributesToArray();
        $event->update(['mode' => $mode] + ($mode === 'gratis'
            ? ['package_deadline_at' => null, 'handover' => 'ambil', 'shipping_fee' => 0] : []));
        AuditLog::record($user, 'event.mode_changed', $event, $event->organization_id, $before);
    }
}
