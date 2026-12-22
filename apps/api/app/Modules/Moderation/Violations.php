<?php

namespace App\Modules\Moderation;

use App\Modules\Moderation\Models\ContentViolation;
use Carbon\CarbonImmutable;

/** Dipakai Stage 4B: dua pelanggaran dalam satu bulan menghanguskan jatah pin dan banner bulan itu. */
class Violations
{
    /** @param  string  $month  bulan kalender WIB, format Y-m */
    public function countInMonth(int $memberProfileId, string $month): int
    {
        return $this->inMonth('member_profile_id', $memberProfileId, $month);
    }

    public function countForUser(int $userId, string $month): int
    {
        return $this->inMonth('user_id', $userId, $month);
    }

    private function inMonth(string $column, int $id, string $month): int
    {
        $start = CarbonImmutable::parse("{$month}-01", 'Asia/Jakarta')->startOfMonth();

        return ContentViolation::query()->where($column, $id)->whereNull('revoked_at')
            ->where('recorded_at', '>=', $start->utc())->where('recorded_at', '<', $start->addMonth()->utc())->count();
    }
}
