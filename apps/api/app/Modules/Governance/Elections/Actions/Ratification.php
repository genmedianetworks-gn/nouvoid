<?php

namespace App\Modules\Governance\Elections\Actions;

use App\Models\User;
use App\Modules\Governance\Actions\TermService;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Elections\ElectionAccess;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionPosition;
use App\Modules\Governance\Models\Appeal;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Decision;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Pengesahan: periode lama selesai, periode tujuan aktif, pemenang mendapat penugasan. Satu transaksi. */
class Ratification extends Guard
{
    public function __construct(ElectionAccess $access, private readonly TermService $terms)
    {
        parent::__construct($access);
    }

    public function ratify(User $actor, Election $election): Election
    {
        if ($election->root_election_id !== null) {
            throw new DomainError('invalid_transition', 'Pengesahan dilakukan pada pemilihan pertama.', 409);
        }
        // Panitia yang sudah mengesahkan tetap dikenali, sehingga kiriman kedua mendapat jawaban tahap.
        $this->requireChair($actor, $election);

        return DB::transaction(function () use ($actor, $election) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($election->organization_id);
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'selesai');

            $chain = $election->chain()->orderBy('id')->lockForUpdate()->get();
            $positions = ElectionPosition::query()->whereIn('election_id', $chain->pluck('id'))->get();
            if ($chain->contains(fn (Election $e) => $e->finalized_at === null)
                || $positions->contains(fn (ElectionPosition $p) => ! in_array($p->state, ['ditetapkan', 'diteruskan'], true))) {
                throw new DomainError('results_not_final', 'Masih ada hasil yang belum ditetapkan.', 409);
            }
            if ($chain->contains(fn (Election $e) => $e->held_at !== null)) {
                $this->requireNotHeld($chain->firstWhere('held_at', '!=', null));
            }
            $decisions = Decision::query()->where('type', 'hasil_pemilihan')->where('subject_type', 'election_positions')
                ->whereIn('subject_id', $positions->pluck('id'))->select('id');
            if (Appeal::query()->whereIn('decision_id', $decisions)->where('status', 'diajukan')->exists()) {
                throw new DomainError('appeal_open', 'Masih ada sengketa yang belum diputus.', 409);
            }
            if ($chain->contains(fn (Election $e) => now()->lessThanOrEqualTo($e->dispute_closes_at))) {
                throw new DomainError('dispute_window_open', 'Masa sanggah belum lewat.', 409);
            }

            $today = EffectivePermissions::today();
            $target = Term::query()->lockForUpdate()->findOrFail($election->target_term_id);
            if ($target->status !== 'draf' || $target->isExpired($today)) {
                throw new DomainError('invalid_schedule', 'Periode tujuan sudah tidak bisa diaktifkan.', 409);
            }
            $running = $this->terms->running($organization);
            if ($running) {
                $this->terms->close($running, $actor, ratifying: true);
            }
            $before = $target->attributesToArray();
            $target->update(['status' => 'aktif', 'starts_on' => min($today, $target->starts_on->toDateString())]);
            AuditLog::record($actor, 'term.activated', $target, $organization->id, $before);

            $winners = [];
            foreach ($positions->where('state', 'ditetapkan') as $position) {
                $candidate = Candidate::query()->findOrFail($position->winner_candidate_id);
                $winners[] = $candidate->id;
                $assignment = BoardAssignment::query()->create([
                    'organization_id' => $organization->id, 'term_id' => $target->id, 'position_id' => $position->position_id,
                    'is_head' => $position->is_head, 'member_profile_id' => $candidate->member_profile_id,
                    'starts_on' => $target->starts_on->toDateString(), 'status' => 'aktif',
                    'election_id' => $position->election_id, 'mandate_basis' => "Hasil {$election->forum}", 'created_by' => $actor->id,
                ]);
                AuditLog::record($actor, 'assignment.created', $assignment, $organization->id);
            }
            $candidates = Candidate::query()->whereIn('election_id', $chain->pluck('id'));
            (clone $candidates)->whereIn('id', $winners)->update(['status' => 'terpilih']);
            (clone $candidates)->whereNotIn('id', $winners)->update(['status' => 'tidak_terpilih']);

            foreach ($chain as $item) {
                $this->save($actor, $item, 'election.ratified', ['status' => 'disahkan', 'ratified_at' => now()]);
            }

            return $election->refresh();
        });
    }
}
