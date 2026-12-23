<?php

namespace App\Modules\Events\Actions;

use App\Models\User;
use App\Modules\Events\CheckinCode;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\MemberProfile;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Daftar hadir gratis: satu pendaftaran satu orang, tanpa invoice dan tanpa pembayaran.
 * Semua perubahan mengunci baris event lebih dulu, sehingga kuota dan pembatalan tidak berebut.
 */
class Attendance
{
    public function __construct(private readonly CheckinCode $code) {}

    public function registerMember(User $user, MemberProfile $member, Event $event, string $key): EventRegistration
    {
        return $this->register($event, $key, ['member' => $member->id], [
            'member_profile_id' => $member->id, 'display_name' => $member->full_name,
            'phone_hash' => $this->phoneHash($user->phone),
        ], $user);
    }

    public function registerGuest(Event $event, string $name, string $phone, string $key): EventRegistration
    {
        $digits = $this->normalize($phone) ?? throw new DomainError('invalid_phone', 'Nomor HP tidak valid.');

        return $this->register($event, $key, ['name' => $name, 'phone' => $digits], [
            'guest_name' => $name, 'display_name' => $this->mask($name),
            'phone' => $digits, 'phone_hash' => $this->phoneHash($digits), 'phone_last4' => substr($digits, -4),
        ], null);
    }

    public function cancel(?User $actor, EventRegistration $registration): EventRegistration
    {
        return DB::transaction(function () use ($actor, $registration) {
            $event = Event::query()->lockForUpdate()->findOrFail($registration->event_id);
            $registration = EventRegistration::query()->lockForUpdate()->findOrFail($registration->id);
            if ($registration->status === 'batal') {
                return $registration;
            }
            if ($registration->ticket_type_id !== null || $registration->status !== 'terdaftar' || ! in_array($event->status, Event::OPEN, true)) {
                throw new DomainError('not_cancellable', 'Pendaftaran ini tidak bisa dibatalkan lagi.', 409);
            }
            $registration->update(['status' => 'batal', 'cancelled_at' => now()]);
            $event->decrement('seats_taken');
            AuditLog::record($actor, 'registration.cancelled', $registration, $event->organization_id);

            return $registration;
        });
    }

    /**
     * Lewat isi QR, atau pilih nama bila QR hilang. Check-in kedua tidak mengubah apa pun.
     *
     * @return array{0: EventRegistration, 1: bool} pendaftaran dan apakah sudah check-in sebelumnya
     */
    public function checkIn(User $actor, Event $event, ?string $qr, ?int $registrationId): array
    {
        return DB::transaction(function () use ($actor, $event, $qr, $registrationId) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->status !== 'berjalan') {
                throw new DomainError('not_checkinable', 'Check-in hanya saat event berjalan.', 409);
            }
            $found = $qr !== null
                ? $this->code->read($qr, $event->id)
                : EventRegistration::query()->where('event_id', $event->id)->find($registrationId);
            if ($found === null) {
                throw new DomainError('invalid_checkin_code', 'Kode tidak dikenal untuk event ini.');
            }
            $registration = EventRegistration::query()->lockForUpdate()->findOrFail($found->id);
            if ($registration->status === 'menunggu_bayar') {
                throw new DomainError('ticket_not_paid', 'Tiket ini belum lunas.', 409);
            }
            if (in_array($registration->status, ['batal', 'dikembalikan'], true)) {
                throw new DomainError('not_checkinable', 'Pendaftaran ini sudah dibatalkan.', 409);
            }
            if ($registration->status === 'hadir') {
                return [$registration, true];
            }
            $registration->update([
                'status' => 'hadir', 'checked_in_at' => now(), 'checked_in_by' => $actor->id,
                'checkin_method' => $qr !== null ? 'qr' : 'manual',
            ]);
            // Barang yang diambil di lokasi diserahkan bersamaan dengan check-in.
            if ($registration->handover_method === 'ambil' && $registration->goods_stock === 'terjual'
                && $registration->goods_status === 'menunggu') {
                $registration->update(['goods_status' => 'diambil', 'goods_handed_at' => now(), 'goods_handed_by' => $actor->id]);
            }
            AuditLog::record($actor, 'registration.checked_in', $registration, $event->organization_id);

            return [$registration, false];
        });
    }

    private function register(Event $event, string $key, array $request, array $attributes, ?User $actor): EventRegistration
    {
        return DB::transaction(function () use ($event, $key, $request, $attributes, $actor) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            ksort($request);
            $fingerprint = hash('sha256', json_encode($request));

            $existing = EventRegistration::query()->where('event_id', $event->id)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if ($existing->request_fingerprint !== $fingerprint) {
                    throw new DomainError('idempotency_conflict', 'Kunci ini sudah dipakai untuk kiriman lain.', 409);
                }

                return $existing;
            }
            if (! in_array($event->status, Event::OPEN, true)) {
                throw new DomainError('event_not_open', 'Daftar hadir event ini tidak sedang dibuka.', 409);
            }

            if ($event->mode === 'berbayar') {
                throw new DomainError('paid_event', 'Event ini berbayar. Beli tiket lewat akun.', 409);
            }

            $phone = $attributes['phone_hash'] ?? null;
            $member = $attributes['member_profile_id'] ?? null;
            $duplicate = EventRegistration::query()->where('event_id', $event->id)->where('status', '!=', 'batal')
                ->where(fn ($q) => $q->when($member, fn ($m) => $m->orWhere('member_profile_id', $member))
                    ->when($phone, fn ($p) => $p->orWhere('phone_hash', $phone)))
                ->exists();
            // Pesan sama untuk semua sebab, supaya nomor orang lain tidak bisa ditebak pemiliknya.
            if ($duplicate) {
                throw new DomainError('already_registered', 'Peserta ini sudah terdaftar.', 409);
            }
            if ($event->quota !== null && $event->seats_taken >= $event->quota) {
                throw new DomainError('event_full', 'Kuota event sudah penuh.', 409);
            }

            $registration = EventRegistration::query()->create($attributes + [
                'event_id' => $event->id, 'status' => 'terdaftar', 'qr_nonce' => Str::random(32), 'consented_at' => now(),
                'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ]);
            $event->increment('seats_taken');
            AuditLog::record($actor, 'registration.created', $registration, $event->organization_id);

            return $registration;
        });
    }

    /** Format 62…, atau null bila bukan nomor telepon. */
    private function normalize(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return preg_match('/^62\d{8,13}$/', $digits) ? $digits : null;
    }

    private function phoneHash(?string $phone): ?string
    {
        $digits = $this->normalize($phone);

        return $digits === null ? null : hash_hmac('sha256', $digits, config('app.key'));
    }

    /** Nama depan dan inisial. */
    private function mask(string $name): string
    {
        $words = preg_split('/\s+/', trim($name));
        $first = array_shift($words);

        return trim($first.' '.implode(' ', array_map(fn (string $w) => mb_strtoupper(mb_substr($w, 0, 1)).'.', $words)));
    }
}
