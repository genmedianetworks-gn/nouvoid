<?php

namespace App\Modules\Moderation;

use App\Modules\Finance\Models\RuleSetting;
use App\Support\DomainError;

/** Saringan kata terlarang. Daftarnya data di rule_settings. */
class ContentFilter
{
    public function check(?string ...$texts): void
    {
        $text = implode("\n", $texts);

        foreach (RuleSetting::list('community.blocked_words') as $word) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/iu', $text)) {
                throw new DomainError('content_rejected', 'Tulisan memuat kata yang tidak diizinkan.');
            }
        }
    }
}
