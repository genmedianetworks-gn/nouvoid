<?php

namespace App\Modules\Governance\Elections\Actions;

use App\Models\User;
use App\Modules\Governance\Elections\ElectionAccess;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Models\AuditLog;
use App\Support\DomainError;

/** Pemeriksaan bersama semua aksi pemilihan. */
abstract class Guard
{
    public function __construct(protected readonly ElectionAccess $access) {}

    protected function requireCommittee(User $user, Election $election): void
    {
        abort_unless($this->access->isCommittee($user, $election), 403);
    }

    protected function requireChair(User $user, Election $election): void
    {
        abort_unless($this->access->isChair($user, $election), 403);
    }

    /** Kunci baris pemilihan; semua perubahan diserialkan lewat sini. */
    protected function lock(Election $election): Election
    {
        return Election::query()->lockForUpdate()->findOrFail($election->id);
    }

    protected function requireStatus(Election $election, string ...$allowed): void
    {
        if (! in_array($election->status, $allowed, true)) {
            throw new DomainError('invalid_transition', 'Tahap pemilihan tidak memungkinkan tindakan ini.', 409);
        }
    }

    /** Musda berhenti selama pusat dalam status quo (keputusan 6B-16). */
    protected function requireNotHeld(Election $election): void
    {
        if ($election->held_at !== null) {
            throw new DomainError('musda_on_hold', 'Musda dihentikan sementara sampai munas disahkan.', 409);
        }
    }

    protected function save(User $actor, Election $election, string $action, array $attributes): Election
    {
        $before = $election->attributesToArray();
        $election->update($attributes);
        AuditLog::record($actor, $action, $election, $election->organization_id, $before);

        return $election;
    }
}
