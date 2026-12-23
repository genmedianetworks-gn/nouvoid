<?php

namespace App\Modules\Finance\Policies;

use App\Models\User;
use App\Modules\Finance\InvoiceAccess;
use App\Modules\Finance\Models\Invoice;

class InvoicePolicy
{
    public function __construct(private readonly InvoiceAccess $access) {}

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->access->canView($user, $invoice);
    }

    public function pay(User $user, Invoice $invoice): bool
    {
        return $this->access->isPayer($user, $invoice) || $this->access->represents($user, $invoice);
    }
}
