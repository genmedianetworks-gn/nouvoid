<?php

namespace App\Modules\Membership\Enums;

enum MemberStatus: string
{
    case Pending = 'pending';
    case Active = 'aktif';
    case Suspended = 'ditangguhkan';
    case Inactive = 'nonaktif';
}
