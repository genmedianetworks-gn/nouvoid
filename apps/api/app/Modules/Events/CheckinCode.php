<?php

namespace App\Modules\Events;

use App\Modules\Events\Models\EventRegistration;

/**
 * Kode kehadiran dan token peserta umum, diturunkan dari nonce sehingga tidak perlu disimpan.
 * Bukan tiket: tidak bernilai uang dan hanya berarti bagi check-in event itu.
 */
class CheckinCode
{
    private const PREFIX = 'YNI-HADIR:';

    /** Isi QR yang diperlihatkan di pintu masuk. */
    public function qr(EventRegistration $registration): string
    {
        return self::PREFIX."{$registration->event_id}:{$registration->id}.".$this->mac('qr', $registration);
    }

    /** Bukti kepemilikan pendaftaran umum: untuk melihat dan membatalkan. Berbeda dari isi QR. */
    public function token(EventRegistration $registration): string
    {
        return $this->mac('token', $registration);
    }

    public function ownsToken(EventRegistration $registration, string $token): bool
    {
        return hash_equals($this->token($registration), $token);
    }

    /** Id pendaftaran bila kode asli dan milik event ini; selain itu null. */
    public function read(string $code, int $eventId): ?EventRegistration
    {
        if (! preg_match('/^'.self::PREFIX.'(\d{1,18}):(\d{1,18})\.([A-Za-z0-9_-]{32})$/', $code, $parts) || (int) $parts[1] !== $eventId) {
            return null;
        }
        $registration = EventRegistration::query()->where('event_id', $eventId)->find((int) $parts[2]);

        return $registration && hash_equals($this->mac('qr', $registration), $parts[3]) ? $registration : null;
    }

    private function mac(string $purpose, EventRegistration $registration): string
    {
        $raw = hash_hmac('sha256', "{$purpose}|{$registration->event_id}|{$registration->id}|{$registration->qr_nonce}", config('app.key'), true);

        return substr(rtrim(strtr(base64_encode($raw), '+/', '-_'), '='), 0, 32);
    }
}
