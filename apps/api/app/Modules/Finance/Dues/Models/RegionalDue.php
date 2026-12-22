<?php

namespace App\Modules\Finance\Dues\Models;

/** Iuran bulanan regional ke pusat. */
class RegionalDue extends Due
{
    public function periodLabel(): string
    {
        return substr((string) $this->period_month, 0, 7);
    }
}
