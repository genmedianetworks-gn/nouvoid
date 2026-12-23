<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\Decision;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerSubscription;
use App\Support\DomainError;

/**
 * Banding pencabutan dikabulkan: status mitra dan langganan terbayar pulih untuk sisa masanya.
 * Banner, voucher, dan slot Official Partner tidak otomatis kembali. Dipanggil di dalam transaksi.
 */
class RestoreRevoked
{
    public function handle(User $reviewer, Decision $decision): Partner
    {
        $partner = Partner::query()->lockForUpdate()->findOrFail($decision->subject_id);
        if ($partner->status !== 'dicabut') {
            throw new DomainError('partner_not_revoked', 'Mitra ini tidak sedang dicabut.', 409);
        }
        if (Partner::query()->where('owner_user_id', $partner->owner_user_id)->where('kind', $partner->kind)
            ->where('status', '!=', 'dicabut')->exists()) {
            throw new DomainError('partner_replaced', 'Pemilik sudah mendaftar ulang; pendaftaran baru harus diselesaikan dulu.', 409);
        }

        $before = $partner->attributesToArray();
        $partner->update([
            'status' => $decision->context['partner_status'], 'revoked_at' => null, 'revoked_by' => null, 'revoke_reason' => null,
        ]);
        PartnerSubscription::query()->where('partner_id', $partner->id)
            ->whereIn('id', $decision->context['subscription_ids'])->where('status', 'dicabut')->get()
            ->each(fn (PartnerSubscription $s) => $s->update(['status' => $s->ends_at->isFuture() ? 'aktif' : 'kedaluwarsa']));
        AuditLog::record($reviewer, 'partner.restored', $partner, null, $before);

        return $partner;
    }
}
