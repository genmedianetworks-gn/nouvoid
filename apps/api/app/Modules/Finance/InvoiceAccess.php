<?php

namespace App\Modules\Finance;

use App\Models\User;
use App\Modules\Events\CommitteeRoles;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Ability;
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
        private readonly CommitteeRoles $committee,
    ) {}

    public function isPayer(User $user, Invoice $invoice): bool
    {
        // Akun sponsor bisa ditautkan sesudah tagihan terbit, jadi dibaca dari sponsorship.
        if ($invoice->purpose === InvoicePurpose::Sponsorship) {
            return $this->sponsorship($invoice)->sponsor_user_id === $user->id;
        }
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
        if ($invoice->purpose === InvoicePurpose::Order || $invoice->purpose->isEventMoney()) {
            return $this->verifiesByTreasurer($user, $invoice);
        }

        return $this->permissions->allows($user, Permission::VerifyPayments, $invoice->organization);
    }

    /** Bendahara mewakili sponsor yang belum punya akun untuk mengunggah bukti (keputusan 7A-3). */
    public function represents(User $user, Invoice $invoice): bool
    {
        if ($invoice->purpose !== InvoicePurpose::Sponsorship) {
            return false;
        }
        $sponsorship = $this->sponsorship($invoice);
        if ($sponsorship->sponsor_user_id !== null) {
            return false;
        }
        $organization = $invoice->organization;

        return $this->finance->canRecordCash($user, $organization)
            || $this->interim->can($user, Ability::UploadSponsorProof, $organization)
            || $this->committee->of($user, $sponsorship->event_id, $organization) === 'bendahara';
    }

    private function sponsorship(Invoice $invoice): Sponsorship
    {
        return Sponsorship::query()->findOrFail($invoice->reference_id);
    }

    /**
     * Pesanan, tiket, dan sponsorship diverifikasi bendahara penerima; ketua hanya bila pembayar
     * atau pengunggahnya bendahara itu.
     */
    private function verifiesByTreasurer(User $user, Invoice $invoice): bool
    {
        $organization = $invoice->organization;
        if ($this->permissions->allows($user, Permission::VerifyPayments, $organization)
            && ($this->finance->canRecordCash($user, $organization)
                || $this->interim->permits($user, Permission::VerifyPayments, $organization))) {
            return true;
        }

        if (! $this->finance->isHead($user, $organization)) {
            return false;
        }
        $parties = [$invoice->payerUser];
        if ($invoice->purpose->isEventMoney() && ($submitter = $invoice->payments()->reorder('id', 'desc')->value('submitted_by'))) {
            $parties[] = User::query()->find($submitter);
        }

        return collect($parties)->filter()->contains(fn (User $party) => $party->id !== $user->id
            && $this->finance->canRecordCash($party, $organization));
    }

    public function canView(User $user, Invoice $invoice): bool
    {
        return $this->isPayer($user, $invoice) || $this->isVerifier($user, $invoice) || $this->represents($user, $invoice);
    }
}
