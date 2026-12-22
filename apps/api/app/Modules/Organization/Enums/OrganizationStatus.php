<?php

namespace App\Modules\Organization\Enums;

enum OrganizationStatus: string
{
    case Submitted = 'diajukan';
    case AwaitingPayment = 'menunggu_bayar';
    case Active = 'aktif';
    case Arrears = 'menunggak';
    case Suspended = 'ditangguhkan';
    case Inactive = 'nonaktif';
}
