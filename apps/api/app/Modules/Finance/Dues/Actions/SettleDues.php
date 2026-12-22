<?php

namespace App\Modules\Finance\Dues\Actions;

use App\Models\User;
use App\Modules\Finance\Dues\Deadlines;
use App\Modules\Finance\Dues\Models\Due;
use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Dues\Models\OrgSubscription;
use App\Modules\Finance\Dues\Models\PrivaterRenewal;
use App\Modules\Finance\Dues\Models\RegionalDue;
use App\Modules\Finance\Dues\Period;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Membership\Models\OrgMember;
use Carbon\CarbonImmutable;

/** Akibat pembayaran pada iuran. Dipanggil di dalam transaksi verifikasi atau penolakan. */
class SettleDues
{
    private const ORGANIZATION_DUES = ['org_subscriptions' => OrgSubscription::class, 'regional_dues' => RegionalDue::class];

    public function __construct(private readonly Standing $standing, private readonly Deadlines $deadlines) {}

    public function verified(Invoice $invoice, User $verifier): void
    {
        if ($invoice->status !== InvoiceStatus::Paid) {
            return;
        }

        if ($model = self::ORGANIZATION_DUES[$invoice->reference_type] ?? null) {
            $due = $model::query()->lockForUpdate()->where('invoice_id', $invoice->id)->first();
            if ($due !== null && in_array($due->status, Due::OPEN, true)) {
                $this->finish($due, $verifier);
                $this->standing->refreshOrganization($due->organization_id);
            }
        } elseif ($invoice->reference_type === 'membership_renewals') {
            $renewal = MembershipRenewal::query()->lockForUpdate()->where('invoice_id', $invoice->id)->first();
            if ($renewal !== null && $renewal->status !== 'lunas') {
                $this->finish($renewal, $verifier);
            }
        } elseif ($invoice->reference_type === 'privater_renewals') {
            $this->extendPrivater($invoice, $verifier);
        }
    }

    /** Bukti ditolak: bila masa unggah ulang sudah habis, tunggakan berlaku sekarang juga. */
    public function rejected(Invoice $invoice): void
    {
        if ($model = self::ORGANIZATION_DUES[$invoice->reference_type] ?? null) {
            $due = $model::query()->where('invoice_id', $invoice->id)->first();
            if ($due !== null && $this->standing->markOverdue($due)) {
                $this->standing->refreshOrganization($due->organization_id);
            }
        } elseif ($invoice->reference_type === 'privater_renewals') {
            $renewal = PrivaterRenewal::query()->where('invoice_id', $invoice->id)->first();
            if ($renewal !== null) {
                $this->standing->refreshPrivater($renewal->member_profile_id);
            }
        }
    }

    private function finish(Due|MembershipRenewal $due, User $verifier): void
    {
        $before = $due->attributesToArray();
        $due->update(['status' => 'lunas', 'paid_at' => now()]);
        AuditLog::record($verifier, 'dues.paid', $due, $due->organization_id, $before);
    }

    private function extendPrivater(Invoice $invoice, User $verifier): void
    {
        $renewal = PrivaterRenewal::query()->lockForUpdate()->where('invoice_id', $invoice->id)->first();
        if ($renewal === null || $renewal->covers_to !== null) {
            return;
        }

        $membership = OrgMember::query()->lockForUpdate()->findOrFail($renewal->org_member_id);
        $uploaded = CarbonImmutable::instance($invoice->payments()->where('status', PaymentStatus::Verified)->get()->max('created_at'))
            ->setTimezone('Asia/Jakarta')->startOfDay();
        $limit = $this->standing->privaterLimit($membership);

        // Tepat waktu: menyambung. Sudah lewat toleransi: dihitung dari tanggal unggah, tanpa tagih mundur.
        $continues = $limit !== null && $this->deadlines->covered($invoice, $this->deadlines->effective($invoice, $limit));
        $from = $continues
            ? CarbonImmutable::parse($membership->paid_until->toDateString(), 'Asia/Jakarta')->addDay()
            : $uploaded;
        $to = Period::lastDay($from, $renewal->periods, $renewal->period_unit);

        $renewal->update(['covers_from' => $from->toDateString(), 'covers_to' => $to->toDateString()]);
        $before = $membership->attributesToArray();
        $membership->update(['paid_until' => $to->toDateString()]);
        AuditLog::record($verifier, 'member.paid_until', $membership, $membership->organization_id, $before);
        $this->standing->refreshPrivater($renewal->member_profile_id);
    }
}
