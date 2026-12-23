<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/** Pendaftaran atau lupa password yang belum dibuktikan dengan kode. */
#[Hidden(['password', 'code_hash'])]
class AccountVerification extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer', 'send_count' => 'integer',
            'window_started_at' => 'datetime', 'last_sent_at' => 'datetime', 'expires_at' => 'datetime',
        ];
    }
}
