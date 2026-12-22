<?php

namespace App\Modules\Finance\Dues;

use Carbon\CarbonImmutable;

class Period
{
    /** Hari terakhir yang tercakup. Bulan yang lebih pendek berakhir di hari terakhirnya. */
    public static function lastDay(CarbonImmutable $start, int $periods, string $unit): CarbonImmutable
    {
        $end = $start->addMonthsNoOverflow($periods * ($unit === 'tahun' ? 12 : 1));

        return $end->day === $start->day ? $end->subDay() : $end;
    }
}
