<?php

namespace App\Modules\Finance;

use App\Models\User;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\InterimRights;

/** Siapa pembayar dan siapa pemverifikasi sebuah tagihan, diturunkan dari objeknya. */
class InvoiceAccess
{
    public function __construct(
        private readonly EffectivePermissions $permissions,
        private readonly FinanceAccess $finance,
        private readonly InterimRights $interim,
    ) {}

    public function isPayer(User $user, Invoice $invoice): bool
    {
        if ($invoice->payer_user_id !== null) {
            return $invoice->payer_user_id === $user->id;
        }
        if ($invoice->payer_member_profile_id !== null) {
            return $invoice->payerMember->user_id === $user->id;
        }

        return $this->permissions->allows($user, Permission::PayOrgBills, $invoice->payerOrganization);
    }

    /** Hanya organisasi penerima. Pembayar bisa saja juga bendahara; lihat VerifyPayment. */
    public function isVerifier(User $user, Invoice $invoice): bool
    {
        if ($invoice->purpose === InvoicePurpose::Order) {
            return $this->verifiesOrder($user, $invoice);
        }

        return $this->permissions->allows($user, Permission::VerifyPayments, $invoice->organization);
    }

    /** Pesanan diverifikasi bendahara penjual; ketua hanya bila pembelinya bendahara itu sendiri. */
    private function verifiesOrder(User $user, Invoice $invoice): bool
    {
        $organization = $invoice->organization;
        if ($this->permissions->allows($user, Permission::VerifyPayments, $organization)
            && ($this->finance->canRecordCash($user, $organization)
                || $this->interim->permits($user, Permission::VerifyPayments, $organization))) {
            return true;
        }

        return $this->finance->isHead($user, $organization) && $invoice->payerUser !== null
            && $this->finance->canRecordCash($invoice->payerUser, $organization);
    }

    public function canView(User $user, Invoice $invoice): bool
    {
        return $this->isPayer($user, $invoice) || $this->isVerifier($user, $invoice);
    }
}
