<?php

namespace App\Modules\Events;

use App\Modules\Events\Models\EventRegistration;

/** Cara nama peserta ditampilkan. */
class Names
{
    /** Pengganti nama tamu yang pernah diundi, setelah masa simpan datanya habis. */
    public const PURGED = 'Peserta umum (data dihapus)';

    /** Nama depan dan inisial. */
    public static function mask(string $name): string
    {
        if ($name === self::PURGED) {
            return $name;
        }
        $words = preg_split('/\s+/', trim($name));
        $first = array_shift($words);

        return trim($first.' '.implode(' ', array_map(fn (string $w) => mb_strtoupper(mb_substr($w, 0, 1)).'.', $words)));
    }

    /** Nama lengkap untuk pengurus dan panitia, tersamar untuk selain itu. Dibaca saat ditampilkan, tidak disalin. */
    public static function of(EventRegistration $registration, bool $full): string
    {
        if (! $full) {
            return $registration->member_profile_id === null ? $registration->display_name : self::mask($registration->display_name);
        }

        return $registration->guest_name ?? $registration->display_name;
    }
}
