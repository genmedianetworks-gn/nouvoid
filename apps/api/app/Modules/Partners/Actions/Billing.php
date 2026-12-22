<?php

namespace App\Modules\Partners\Actions;

use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerSubscription;

/** Tagihan mitra: ke akun pemilik, diterima pusat secara penuh. */
class Billing
{
    public function __construct(private readonly IssueInvoice $invoices) {}

    public function bill(PartnerSubscription $subscription, Partner $partner): void
    {
        $invoice = $this->invoices->handle(
            Organization::national(), $partner->owner, InvoicePurpose::PartnerSubscription,
            'partner_subscriptions', $subscription->id, "mitra-langganan-{$subscription->id}", $subscription->amount_due,
        );
        $subscription->update(['invoice_id' => $invoice->id, 'status' => 'menunggu_bayar']);
    }
}
