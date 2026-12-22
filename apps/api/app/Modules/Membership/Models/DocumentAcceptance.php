<?php

namespace App\Modules\Membership\Models;

use Illuminate\Database\Eloquent\Model;

/** Bukti persetujuan dokumen; hanya bertambah. */
class DocumentAcceptance extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
