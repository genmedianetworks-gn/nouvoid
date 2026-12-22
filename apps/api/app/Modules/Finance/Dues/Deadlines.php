<?php

namespace App\Modules\Finance\Dues;

use App\Modules\Finance\Enums\PaymentStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\RuleSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Tenggat dihitung dari waktu bukti diunggah (waktu server), bukan waktu diverifikasi
 * dan bukan tanggal transfer yang diisi pembayar.
 */
class Deadlines
{
    /**
     * Tenggat efektif. Bukti yang masuk tepat waktu lalu ditolak memberi masa unggah ulang.
     * Unggah ulang di masa itu tidak membuka masa baru.
     */
    public function effective(?Invoice $invoice, CarbonInterface $due): CarbonImmutable
    {
        $deadline = CarbonImmutable::instance($due);
        if ($invoice === null) {
            return $deadline;
        }

        $days = RuleSetting::int('dues.reupload_days');
        foreach ($invoice->payments()->where('status', PaymentStatus::Rejected)->where('created_at', '<=', $due)->get() as $payment) {
            $window = CarbonImmutable::instance($payment->verified_at)->setTimezone('Asia/Jakarta')
                ->addDays($days)->endOfDay()->startOfSecond();
            $deadline = $deadline->max($window);
        }

        return $deadline;
    }

    /** Payment menunggu atau terverifikasi yang diunggah sebelum batas mencukupi tagihannya. */
    public function covered(?Invoice $invoice, CarbonInterface $deadline): bool
    {
        return $invoice !== null && $invoice->payments()
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Verified])
            ->where('created_at', '<=', $deadline)->sum('amount') >= $invoice->amount;
    }

    public function overdue(?Invoice $invoice, CarbonInterface $due): bool
    {
        $deadline = $this->effective($invoice, $due);

        return now()->greaterThan($deadline) && ! $this->covered($invoice, $deadline);
    }
}
