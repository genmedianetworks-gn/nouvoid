<?php

namespace App\Modules\Membership\Actions;

use App\Modules\Membership\Models\ChapterRegistration;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;

trait ChecksChapterName
{
    /** Nama unik per regional tanpa membedakan huruf besar, termasuk pengajuan yang masih berjalan. */
    private function requireFreeName(int $regionalId, string $name, ?int $ownRegistration = null): void
    {
        $taken = Organization::query()->where('parent_id', $regionalId)->whereRaw('lower(name) = lower(?)', [$name])->exists()
            || ChapterRegistration::query()->where('regional_id', $regionalId)->whereRaw('lower(name) = lower(?)', [$name])
                ->whereIn('status', ChapterRegistration::OPEN)->whereKeyNot($ownRegistration ?? 0)->exists();

        if ($taken) {
            throw $this->nameTaken();
        }
    }

    private function nameTaken(): DomainError
    {
        return new DomainError('chapter_name_taken', 'Nama chapter ini sudah dipakai di regional tersebut.', 409);
    }
}
