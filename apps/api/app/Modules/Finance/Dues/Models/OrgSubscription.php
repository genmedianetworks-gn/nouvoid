<?php

namespace App\Modules\Finance\Dues\Models;

/** Registrasi ulang tahunan chapter. */
class OrgSubscription extends Due
{
    public function periodLabel(): string
    {
        return (string) $this->period_year;
    }
}
