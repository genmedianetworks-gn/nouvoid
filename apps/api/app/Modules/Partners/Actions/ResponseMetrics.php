<?php

namespace App\Modules\Partners\Actions;

use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Partners\Models\Inquiry;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\WorkCalendar;
use Illuminate\Support\Facades\DB;

/** Label Fast Response dihitung dari pesan, tidak pernah diberi manual. */
class ResponseMetrics
{
    public function __construct(private readonly WorkCalendar $calendar) {}

    public function compute(): void
    {
        foreach (Partner::query()->where('status', 'lolos')->get() as $partner) {
            $this->computeFor($partner);
        }
    }

    public function computeFor(Partner $partner): void
    {
        $since = now()->subDays(RuleSetting::int('partners.response.window_days'));
        $inquiries = Inquiry::query()->where('partner_id', $partner->id)->where('created_at', '>=', $since)->get();
        $target = RuleSetting::int('partners.response.target_minutes');
        $minutes = fn (Inquiry $i) => $this->calendar->workingMinutes($i->created_at, $i->first_reply_at ?? now());

        // Yang belum dibalas dan tenggatnya belum lewat belum bisa dinilai.
        $chats = $inquiries->where('type', 'chat')->filter(fn (Inquiry $i) => $i->first_reply_at || $minutes($i) >= $target);
        $onTarget = $chats->filter(fn (Inquiry $i) => $i->first_reply_at && $minutes($i) < $target)->count();
        $complaints = $inquiries->where('type', 'komplain')->map(fn (Inquiry $i) => [
            'deadline' => $this->calendar->deadline($i->created_at, RuleSetting::int('partners.response.complaint_hours')),
            'reply' => $i->first_reply_at,
        ])->filter(fn (array $c) => $c['reply'] || $c['deadline']->isPast());
        $inTime = $complaints->filter(fn (array $c) => $c['reply'] && $c['reply'] <= $c['deadline'])->count();
        $replied = $chats->whereNotNull('first_reply_at');
        $percent = $chats->count() ? intdiv($onTarget * 100, $chats->count()) : null;

        DB::table('partner_response_metrics')->updateOrInsert(
            ['partner_id' => $partner->id, 'period' => now('Asia/Jakarta')->toDateString()],
            [
                'chats' => $chats->count(), 'percent_on_target' => $percent,
                'avg_reply_minutes' => $replied->count() ? (int) round($replied->avg($minutes)) : null,
                'complaints' => $complaints->count(), 'complaints_on_time' => $inTime,
                'fast_response' => $chats->count() >= RuleSetting::int('partners.response.min_chats')
                    && $percent >= RuleSetting::int('partners.response.percent') && $inTime === $complaints->count(),
                'computed_at' => now(),
            ],
        );
    }

    public function isFast(Partner $partner): bool
    {
        return (bool) $partner->benefit('fast_response') && (bool) DB::table('partner_response_metrics')
            ->where('partner_id', $partner->id)->orderByDesc('period')->value('fast_response');
    }
}
