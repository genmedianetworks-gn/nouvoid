<?php

namespace App\Modules\Identity\Mail;

use Illuminate\Mail\Mailable;

/** Kode verifikasi, atau pemberitahuan bahwa email sudah punya akun (tanpa kode). */
class AccountMail extends Mailable
{
    public function __construct(public readonly ?string $code, public readonly string $purpose) {}

    public function build(): static
    {
        $text = match (true) {
            $this->code === null => 'Email ini sudah punya akun. Silakan masuk, atau pakai menu lupa password.',
            $this->purpose === 'reset' => "Kode untuk mengganti password: {$this->code}",
            default => "Kode pendaftaran akun: {$this->code}",
        };

        return $this->subject('Yamaha Nouvo Indonesia')
            ->html('<p>'.e($text).'</p><p>Abaikan email ini bila bukan Anda yang meminta.</p>');
    }
}
