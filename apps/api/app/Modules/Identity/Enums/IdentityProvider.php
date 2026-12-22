<?php

namespace App\Modules\Identity\Enums;

enum IdentityProvider: string
{
    case Google = 'google';
    case Apple = 'apple';
}
