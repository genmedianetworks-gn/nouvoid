<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;

/** Berkas privat. Path dan disk tidak pernah dikirim ke client. */
class PaymentProof extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];
}
