<?php

namespace App\Modules\Partners;

use App\Modules\Finance\Models\RuleSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Jam dan hari kerja menurut WIB, dari rule_settings. */
class WorkCalendar
{
    /** Menit jam kerja yang berlalu antara dua waktu. */
    public function workingMinutes(CarbonInterface $from, CarbonInterface $to): int
    {
        $days = RuleSetting::list('partners.work_days');
        [$open, $close] = RuleSetting::list('partners.work_hours');
        $from = CarbonImmutable::instance($from)->setTimezone('Asia/Jakarta');
        $to = CarbonImmutable::instance($to)->setTimezone('Asia/Jakarta');
        $minutes = 0;

        for ($day = $from->startOfDay(); $day <= $to; $day = $day->addDay()) {
            if (! in_array($day->dayOfWeekIso, $days, true)) {
                continue;
            }
            $start = max($from, $day->setTime($open, 0));
            $end = min($to, $day->setTime($close, 0));
            $minutes += $end > $start ? (int) $start->diffInMinutes($end) : 0;
        }

        return $minutes;
    }

    /** Tenggat N jam yang hanya berjalan pada hari kerja. */
    public function deadline(CarbonInterface $from, int $hours): CarbonImmutable
    {
        $days = RuleSetting::list('partners.work_days');
        $at = CarbonImmutable::instance($from)->setTimezone('Asia/Jakarta');
        $left = $hours * 60;

        while ($left > 0) {
            $next = $at->addDay()->startOfDay();
            if (! in_array($at->dayOfWeekIso, $days, true)) {
                $at = $next;

                continue;
            }
            $today = (int) ceil($at->diffInMinutes($next));
            if ($today >= $left) {
                return $at->addMinutes($left);
            }
            $left -= $today;
            $at = $next;
        }

        return $at;
    }
}
