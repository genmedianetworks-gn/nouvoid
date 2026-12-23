<?php

namespace App\Modules\Organization\Documents;

use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Organization\Models\Organization;

/** Versi AD/ART yang disetujui pendaftar: dokumen nasional yang berlaku, atau penanda awal bila belum ada. */
final class AdartVersion
{
    public static function current(): string
    {
        return OrgDocument::query()->where('organization_id', Organization::national()->id)
            ->where('type', 'ad_art')->where('status', 'berlaku')->value('version')
            ?? RuleSetting::string('membership.adart_version');
    }
}
