<?php

namespace App\Modules\Identity\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

class DeletionScheduledMail extends Mailable implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public readonly CarbonImmutable $when) {}

    public function build(): static
    {
        $date = $this->when->setTimezone('Asia/Jakarta')->locale('id')->translatedFormat('j F Y');

        return $this->subject('Penghapusan akun Nouvo Indonesia')->html(
            '<p>'.e("Akun Anda akan dihapus pada {$date}.").'</p>'
            .'<p>Untuk membatalkan, masuk ke akun lalu tekan Batalkan di halaman Hapus akun sebelum tanggal itu.</p>'
        );
    }
}
