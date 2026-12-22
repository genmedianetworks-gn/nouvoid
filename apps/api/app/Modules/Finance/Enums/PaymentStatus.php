<?php

namespace App\Modules\Finance\Enums;

enum PaymentStatus: string
{
    case Pending = 'menunggu_verifikasi';
    case Verified = 'terverifikasi';
    case Rejected = 'ditolak';
}
