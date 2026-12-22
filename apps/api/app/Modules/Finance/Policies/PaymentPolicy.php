<?php

namespace App\Modules\Finance\Policies;

use App\Models\User;
use App\Modules\Finance\InvoiceAccess;
use App\Modules\Finance\Models\Payment;

class PaymentPolicy
{
    public function __construct(private readonly InvoiceAccess $access) {}

    /** Termasuk membuka bukti transfer. */
    public function view(User $user, Payment $payment): bool
    {
        return $this->access->canView($user, $payment->invoice);
    }

    public function verify(User $user, Payment $payment): bool
    {
        return $this->access->isVerifier($user, $payment->invoice);
    }
}
