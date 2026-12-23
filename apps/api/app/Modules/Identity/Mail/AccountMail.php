<?php

namespace App\Modules\Identity\Mail;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

/** Kode verifikasi, atau pemberitahuan bahwa email sudah punya akun (tanpa kode). */
class AccountMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    // Dikirim lewat antrean dan diulang bila penyedia email gagal; isinya (kode) dienkripsi di antrean.
    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public readonly ?string $code, public readonly string $purpose) {}

    public function build(): static
    {
        $text = match (true) {
            $this->code === null => 'Email ini sudah punya akun. Silakan masuk, atau pakai menu lupa password.',
            $this->purpose === 'hapus' => "Kode untuk menghapus akun: {$this->code}",
            $this->purpose === 'reset' => "Kode untuk mengganti password: {$this->code}",
            default => "Kode pendaftaran akun: {$this->code}",
        };

        return $this->subject('Nouvo Indonesia')
            ->html('<p>'.e($text).'</p><p>Abaikan email ini bila bukan Anda yang meminta.</p>');
    }
}
