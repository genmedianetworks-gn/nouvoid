<?php

namespace App\Modules\Moderation\Models;

use Illuminate\Database\Eloquent\Model;

class RuleAcceptance extends Model
{
    protected $table = 'community_rule_acceptances';

    public $timestamps = false;

    protected $guarded = [];
}
