<?php

namespace App\Modules\Finance\Dues\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\CloseInvoice;
use App\Modules\Finance\Dues\Models\Due;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Pembebasan iuran organisasi. Tagihan yang sudah menerima uang tidak bisa dibebaskan. */
class WaiveDue
{
    public function __construct(private readonly CloseInvoice $close, private readonly Standing $standing) {}

    public function handle(User $actor, Due $due, string $reason): Due
    {
        return DB::transaction(function () use ($actor, $due, $reason) {
            $invoice = $due->invoice()->lockForUpdate()->first();
            $due = $due->newQuery()->lockForUpdate()->findOrFail($due->getKey());

            if (! in_array($due->status, Due::OPEN, true)) {
                throw new DomainError('dues_not_waivable', 'Iuran ini sudah selesai.', 409);
            }
            if ($invoice !== null && $invoice->status->isOpen()) {
                if ($invoice->paid_amount > 0 || $invoice->hasPendingPayment()) {
                    throw new DomainError('payment_in_progress', 'Sudah ada pembayaran untuk iuran ini.', 409);
                }
                $this->close->cancel($invoice, $actor);
            }

            $before = $due->attributesToArray();
            $due->update(['status' => 'dibebaskan', 'waived_by' => $actor->id, 'waived_at' => now(), 'waiver_reason' => $reason]);
            AuditLog::record($actor, 'dues.waived', $due, $due->organization_id, $before);
            $this->standing->refreshOrganization($due->organization_id);

            return $due;
        });
    }
}
