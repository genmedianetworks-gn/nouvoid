<?php

namespace App\Modules\Finance\Dues\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\CloseInvoice;
use App\Modules\Finance\Actions\Idempotent;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Dues\Models\PrivaterRenewal;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Beberapa periode dalam satu tagihan dan satu bukti. Satu perpanjangan terbuka per anggota. */
class RenewPrivater
{
    use Idempotent;

    public const PERIODS = [1, 3, 6, 12];

    public function __construct(
        private readonly IssueInvoice $invoices,
        private readonly CloseInvoice $close,
        private readonly Standing $standing,
    ) {}

    /** Tarif privater sama untuk registrasi dan perpanjangan. */
    public static function tariff(): ?FeeSchedule
    {
        $schedule = FeeSchedule::current(Organization::national(), InvoicePurpose::MemberRegistration);

        return $schedule?->period_unit === 'sekali' ? null : $schedule;
    }

    public function handle(User $user, int $periods, string $key): PrivaterRenewal
    {
        $fingerprint = $this->fingerprint(['periods' => $periods]);

        return DB::transaction(function () use ($user, $periods, $key, $fingerprint) {
            // Semua permintaan seorang anggota antre di baris profilnya.
            $member = MemberProfile::query()->lockForUpdate()->where('user_id', $user->id)->first();
            if ($member === null || $member->type !== MemberType::Privater) {
                throw new DomainError('not_privater', 'Perpanjangan ini hanya untuk anggota privater.');
            }
            if (! in_array($member->status, [MemberStatus::Active, MemberStatus::Suspended], true)) {
                throw new DomainError('member_inactive', 'Keanggotaan Anda tidak aktif.');
            }
            if ($replay = $this->replay(PrivaterRenewal::query()->where('member_profile_id', $member->id)->where('idempotency_key', $key)->first(), $fingerprint)) {
                return $replay;
            }

            $membership = $member->activeMembership()->first()
                ?? throw new DomainError('member_inactive', 'Keanggotaan Anda tidak aktif.');
            $schedule = self::tariff() ?? throw new DomainError('fee_not_set', 'Tarif privater belum diatur.');
            if (! in_array($periods, self::PERIODS, true) || ($schedule->period_unit === 'tahun' && $periods !== 1)) {
                throw new DomainError('invalid_periods', 'Jumlah periode tidak tersedia.');
            }

            $open = PrivaterRenewal::query()->where('org_member_id', $membership->id)
                ->whereHas('invoice', fn ($q) => $q->whereIn('status', ['terbit', 'sebagian']))->first();
            if ($open !== null) {
                $invoice = $open->invoice()->lockForUpdate()->first();
                if ($invoice->paid_amount > 0 || $invoice->hasPendingPayment()) {
                    throw new DomainError('payment_in_progress', 'Masih ada perpanjangan yang sedang dibayar.', 409);
                }
                if ($open->periods === $periods && $invoice->amount === $schedule->amount * $periods) {
                    return $open;
                }
                $this->close->cancel($invoice, $user);
            }

            $renewal = PrivaterRenewal::query()->create([
                'member_profile_id' => $member->id, 'org_member_id' => $membership->id, 'periods' => $periods,
                'period_unit' => $schedule->period_unit, 'idempotency_key' => $key, 'request_fingerprint' => $fingerprint,
            ]);
            $limit = $this->standing->privaterLimit($membership);
            $due = $limit !== null && $limit->isFuture() ? $limit
                : CarbonImmutable::now('Asia/Jakarta')->addDays(RuleSetting::int('invoice.default_due_days'))->endOfDay()->startOfSecond();
            $invoice = $this->invoices->handle(Organization::national(), $member, InvoicePurpose::Renewal, 'privater_renewals',
                $renewal->id, "dues-privater-{$renewal->id}", actor: $user, periods: $periods, schedule: $schedule, dueAt: $due);
            $renewal->update(['invoice_id' => $invoice->id]);

            return $renewal;
        });
    }
}
