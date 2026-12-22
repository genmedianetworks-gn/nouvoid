<?php

namespace App\Modules\Finance\Enums;

enum InvoiceStatus: string
{
    case Issued = 'terbit';
    case Partial = 'sebagian';
    case Paid = 'lunas';
    case Cancelled = 'batal';
    case Expired = 'kedaluwarsa';

    public function isOpen(): bool
    {
        return $this === self::Issued || $this === self::Partial;
    }
}
