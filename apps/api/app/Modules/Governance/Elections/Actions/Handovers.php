<?php

namespace App\Modules\Governance\Elections\Actions;

use App\Models\User;
use App\Modules\Governance\Elections\Models\CommitteeMember;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\Handover;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Sertijab ke panitia memulai status quo; sertijab ke pengurus baru dicatat sesudah pengesahan. */
class Handovers extends Guard
{
    public function record(User $actor, Election $election, array $data): Handover
    {
        $this->requireChair($actor, $election);

        return DB::transaction(function () use ($actor, $election, $data) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($election->organization_id);
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            if ($election->root_election_id !== null) {
                throw new DomainError('invalid_transition', 'Sertijab dicatat pada pemilihan pertama.', 409);
            }
            $type = $data['type'];
            if (Handover::query()->where('election_id', $election->id)->where('type', $type)->exists()) {
                throw new DomainError('handover_exists', 'Sertijab ini sudah dicatat.', 409);
            }
            $this->requireStatus($election, $type === 'ke_panitia' ? 'pendaftaran' : 'disahkan');

            $chair = CommitteeMember::query()->with('member')->where('election_id', $election->id)->where('role', 'ketua')->sole();
            $head = fn (?int $termId) => BoardAssignment::query()->with('memberProfile')->where('term_id', $termId)
                ->where('is_head', true)->orderByDesc('id')->first()?->memberProfile->full_name;
            $running = Term::query()->where('organization_id', $organization->id)->whereIn('status', ['aktif', 'pemilihan'])->first();

            $handover = Handover::query()->create([
                'organization_id' => $organization->id, 'election_id' => $election->id, 'type' => $type,
                'from_name' => $type === 'ke_panitia' ? ($head($running?->id) ?? 'Pengurus lama') : $chair->member->full_name,
                'to_name' => $type === 'ke_panitia' ? $chair->member->full_name : ($head($election->target_term_id) ?? 'Pengurus baru'),
                'handed_on' => $data['handed_on'], 'minutes' => $data['minutes'], 'recorded_by' => $actor->id,
            ]);
            AuditLog::record($actor, 'election.handover', $handover, $organization->id);

            if ($type === 'ke_panitia') {
                if ($running?->status === 'aktif') {
                    $before = $running->attributesToArray();
                    $running->update(['status' => 'pemilihan']);
                    AuditLog::record($actor, 'term.election', $running, $organization->id, $before);
                }
                if ($election->forum === 'munas') {
                    $this->holdRegionalElections($actor);
                }
            }

            return $handover;
        });
    }

    private function holdRegionalElections(User $actor): void
    {
        Election::query()->where('forum', 'musda')->where('status', '!=', 'disahkan')->whereNull('held_at')
            ->orderBy('id')->lockForUpdate()->get()
            ->each(fn (Election $musda) => $this->save($actor, $musda, 'election.held', ['held_at' => now()]));
    }
}
