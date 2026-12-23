<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Finance\Actions\CloseInvoice;
use App\Modules\Finance\Enums\InvoiceStatus;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Actions\Decisions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\GuaranteeClaim;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerSubscription;
use App\Modules\Partners\Models\Placement;
use App\Modules\Partners\Models\Voucher;
use App\Modules\Partners\PartnerAccess;
use Illuminate\Support\Facades\DB;

/** Pencabutan hanya oleh pusat. Ulasan tidak disentuh dan biaya tidak dikembalikan. */
class Revoke
{
    public function __construct(private readonly PartnerAccess $access, private readonly Slots $slots, private readonly CloseInvoice $invoices, private readonly Decisions $decisions) {}

    public function handle(User $user, Partner $partner, string $reason): Partner
    {
        return DB::transaction(function () use ($user, $partner, $reason) {
            // Urutan kunci: invoice dulu, baru mitra, sama dengan verifikasi pembayaran.
            $invoiceIds = $partner->subscriptions()->whereNotNull('invoice_id')->pluck('invoice_id')
                ->merge(Placement::query()->where('partner_id', $partner->id)->whereNotNull('invoice_id')->pluck('invoice_id'));
            $open = Invoice::query()->whereIn('id', $invoiceIds)->where('status', InvoiceStatus::Issued)->orderBy('id')->lockForUpdate()->get();

            $partner = Partner::query()->lockForUpdate()->findOrFail($partner->id);
            $this->access->requireStaff($user, Permission::RevokePartners, $partner);
            $this->access->requireNotRevoked($partner);

            foreach ($open as $invoice) {
                // Yang buktinya sedang diperiksa ditinggal; verifikasinya akan ditolak.
                if (! $invoice->hasPendingPayment()) {
                    $this->invoices->cancel($invoice, $user);
                }
            }
            $before = $partner->attributesToArray();
            $context = [
                'partner_status' => $partner->status,
                'subscription_ids' => $partner->subscriptions()->where('status', 'aktif')->pluck('id')->all(),
            ];
            $partner->update(['status' => 'dicabut', 'revoked_at' => now(), 'revoked_by' => $user->id, 'revoke_reason' => $reason]);
            $partner->subscriptions()->whereIn('status', PartnerSubscription::OPEN)->get()->each->update(['status' => 'batal']);
            $partner->subscriptions()->where('status', 'aktif')->get()->each->update(['status' => 'dicabut']);
            Placement::query()->where('partner_id', $partner->id)->whereIn('status', ['diajukan', 'disetujui'])->where('ends_at', '>', now())
                ->get()->each->update(['status' => 'dibatalkan']);
            Voucher::query()->where('partner_id', $partner->id)->whereIn('status', ['diajukan', 'disetujui'])->get()
                ->each->update(['status' => 'dihentikan']);
            GuaranteeClaim::query()->where('partner_id', $partner->id)->whereIn('status', ['diajukan', 'disetujui'])->get()
                ->each->update(['status' => 'ditolak', 'rejection_reason' => 'Mitra dicabut.']);
            AuditLog::record($user, 'partner.revoked', $partner, null, $before);
            $this->slots->drop($partner);
            $this->decisions->store($user, [
                'type' => 'pencabutan_mitra', 'organization_id' => Organization::national()->id, 'decider_level' => 'nasional',
                'subject_type' => $partner->getTable(), 'subject_id' => $partner->id,
                'subject_label' => 'Pencabutan mitra '.$partner->business_name, 'affected_user_id' => $partner->owner_user_id,
                'basis' => $reason, 'context' => $context,
            ]);

            return $partner;
        });
    }
}
