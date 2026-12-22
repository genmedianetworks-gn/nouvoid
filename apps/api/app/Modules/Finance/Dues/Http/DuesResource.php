<?php

namespace App\Modules\Finance\Dues\Http;

use App\Modules\Finance\Dues\Models\Due;
use App\Modules\Finance\Dues\Models\MembershipRenewal;
use App\Modules\Finance\Dues\Models\RegionalDue;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Organization\Models\Organization;
use Carbon\CarbonInterface;

class DuesResource
{
    /** Iuran organisasi. Hanya untuk yang sudah lolos DuesAccess, karena memuat nominal. */
    public function due(Due $due, bool $canWaive): array
    {
        return [
            'id' => $due->id,
            'organization' => $this->organization($due->organization),
            'period' => $due->periodLabel(),
            'amount' => $due->amount,
            'status' => $due->status,
            'due_at' => $this->time($due->due_at),
            'proof_pending' => $due->invoice?->hasPendingPayment() ?? false,
            'reminder_due' => $this->reminder($due->invoice, $due->due_at, $due instanceof RegionalDue),
            'invoice_id' => $due->invoice_id,
            'waiver_reason' => $due->waiver_reason,
            'can_waive' => $canWaive && in_array($due->status, Due::OPEN, true) && ! ($due->invoice?->hasPendingPayment() ?? false),
        ];
    }

    public function renewal(MembershipRenewal $renewal): array
    {
        return [
            'id' => $renewal->id,
            'year' => $renewal->period_year,
            'amount' => $renewal->amount,
            'status' => $renewal->status,
            'due_at' => $this->time($renewal->due_at),
            'arrears_effect' => $renewal->arrears_effect,
            'invoice_id' => $renewal->invoice_id,
        ];
    }

    public function organization(Organization $organization): array
    {
        return ['id' => $organization->id, 'type' => $organization->type->value, 'name' => $organization->name];
    }

    public function time(?CarbonInterface $time): ?string
    {
        return $time?->setTimezone('Asia/Jakarta')->toIso8601String();
    }

    /** Pengingat di aplikasi: tagihan masih terbuka dan tenggatnya sudah dekat. */
    public function reminder(?Invoice $invoice, CarbonInterface $due, bool $monthly): bool
    {
        $days = RuleSetting::int($monthly ? 'dues.reminder_days_monthly' : 'dues.reminder_days_yearly');

        return ($invoice?->status->isOpen() ?? false) && now()->addDays($days)->greaterThanOrEqualTo($due);
    }
}
