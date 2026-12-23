<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\Models\Event;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class EventLifecycle
{
    private const FROM = [
        'dibuka' => ['draf'], 'berjalan' => ['dibuka'], 'selesai' => ['berjalan'],
        'dibatalkan' => ['draf', 'dibuka', 'berjalan'],
    ];

    /** Isian yang masih boleh diubah pada tiap status. */
    private const EDITABLE = [
        'draf' => ['type', 'title', 'description', 'location', 'starts_at', 'ends_at', 'quota'],
        'dibuka' => ['title', 'description', 'location', 'starts_at', 'ends_at', 'quota'],
        'berjalan' => ['description'],
    ];

    public function create(User $user, Organization $organization, array $data): Event
    {
        return DB::transaction(function () use ($user, $organization, $data) {
            $event = new Event($data + [
                'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
                'created_by' => $user->id,
            ]);
            $this->assertValid($event);
            $event->save();
            AuditLog::record($user, 'event.created', $event, $organization->id);

            return $event->refresh();
        });
    }

    public function update(User $user, Event $event, array $data): Event
    {
        return DB::transaction(function () use ($user, $event, $data) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if (array_diff(array_keys($data), self::EDITABLE[$event->status] ?? []) !== []) {
                throw new DomainError('event_locked', 'Isian ini tidak bisa diubah pada status event sekarang.', 409);
            }
            $before = $event->attributesToArray();
            $event->fill($data);
            $this->assertValid($event);
            $event->save();
            AuditLog::record($user, 'event.updated', $event, $event->organization_id, $before);

            return $event;
        });
    }

    public function move(User $user, Event $event, string $to, ?string $reason = null): Event
    {
        return DB::transaction(function () use ($user, $event, $to, $reason) {
            if ($to === 'dibatalkan') {
                app(EventMoney::class)->lockInvoices($event->id);
            }
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if (! in_array($event->status, self::FROM[$to], true)) {
                throw new DomainError('invalid_transition', "Event berstatus {$event->status} tidak bisa menjadi {$to}.", 409);
            }
            $before = $event->attributesToArray();
            $event->status = $to;
            if (in_array($to, ['selesai', 'dibatalkan'], true)) {
                $event->closed_at = now();
            }
            if ($to === 'dibatalkan') {
                $event->cancel_reason = $reason;
                // Tiket lunas dan dana sponsor menjadi kewajiban pengembalian. Jejak check-in tetap tersimpan.
                app(EventMoney::class)->cancelEvent($user, $event, (string) $reason);
                app(PrizeDraws::class)->voidAll($event);
                $event->registrations()->whereIn('status', ['terdaftar', 'hadir'])
                    ->update(['status' => 'batal', 'cancelled_at' => now(), 'updated_at' => now()]);
                $event->seats_taken = 0;
            }
            $event->save();
            AuditLog::record($user, "event.{$to}", $event, $event->organization_id, $before);

            return $event;
        });
    }

    private function assertValid(Event $event): void
    {
        if ($event->type === 'event_nasional' && $event->organization_type !== 'nasional') {
            throw new DomainError('invalid_event_type', 'Event nasional hanya bisa diselenggarakan pengurus pusat.');
        }
        if ($event->ends_at <= $event->starts_at) {
            throw new DomainError('invalid_schedule', 'Waktu selesai harus sesudah waktu mulai.');
        }
        if ($event->quota !== null && $event->quota < (int) $event->seats_taken) {
            throw new DomainError('quota_below_taken', 'Kuota tidak boleh di bawah jumlah yang sudah mendaftar.', 409);
        }
    }
}
