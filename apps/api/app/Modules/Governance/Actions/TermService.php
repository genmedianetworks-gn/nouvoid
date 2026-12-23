<?php

namespace App\Modules\Governance\Actions;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class TermService
{
    public function __construct(private readonly EffectivePermissions $permissions) {}

    public function create(Organization $organization, array $data, ?User $actor): Term
    {
        return DB::transaction(function () use ($organization, $data, $actor) {
            $term = Term::query()->create([
                'organization_id' => $organization->id, 'name' => $data['name'],
                'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'], 'status' => 'draf',
            ]);
            AuditLog::record($actor, 'term.created', $term, $organization->id);

            return $term;
        });
    }

    /** $actor kosong berarti perintah di server. */
    public function update(Term $term, array $data, ?User $actor): Term
    {
        return DB::transaction(function () use ($term, $data, $actor) {
            $term = Term::query()->lockForUpdate()->findOrFail($term->id);
            if ($term->status === 'selesai') {
                throw new DomainError('term_finished', 'Periode yang sudah selesai tidak bisa diubah.', 409);
            }

            $before = $term->attributesToArray();
            $term->fill($data);
            if ($term->ends_on->lt($term->starts_on)) {
                throw new DomainError('invalid_date', 'Tanggal selesai mendahului tanggal mulai.');
            }
            $term->save();
            AuditLog::record($actor, 'term.updated', $term, $term->organization_id, $before);

            return $term;
        });
    }

    public function delete(Term $term, User $actor): void
    {
        DB::transaction(function () use ($term, $actor) {
            $term = Term::query()->lockForUpdate()->findOrFail($term->id);
            if ($term->status !== 'draf' || BoardAssignment::query()->where('term_id', $term->id)->exists()) {
                throw new DomainError('term_in_use', 'Hanya periode draf tanpa penugasan yang bisa dihapus.', 409);
            }
            if (Election::query()->where('target_term_id', $term->id)->exists()) {
                throw new DomainError('election_open', 'Periode ini tujuan sebuah pemilihan.', 409);
            }
            AuditLog::record($actor, 'term.deleted', $term, $term->organization_id, $term->attributesToArray());
            $term->delete();
        });
    }

    public function activate(Term $term, ?User $actor): Term
    {
        return DB::transaction(function () use ($term, $actor) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($term->organization_id);
            $term = Term::query()->lockForUpdate()->findOrFail($term->id);

            if (! $this->permissions->isRunning($organization)) {
                throw new DomainError('organization_not_running', 'Organisasi sedang tidak berjalan.', 409);
            }
            if ($term->status !== 'draf') {
                throw new DomainError('term_not_draft', 'Hanya periode draf yang bisa diaktifkan.', 409);
            }
            if ($term->isExpired(EffectivePermissions::today())) {
                throw new DomainError('term_expired', 'Tanggal selesai periode sudah lewat.');
            }
            $this->requireNoElection($organization->id);

            $this->closeExpired($organization, $actor);
            if ($this->running($organization)) {
                throw new DomainError('term_already_active', 'Masih ada periode aktif.', 409);
            }

            $before = $term->attributesToArray();
            $term->update(['status' => 'aktif']);
            AuditLog::record($actor, 'term.activated', $term, $organization->id, $before);

            return $term;
        });
    }

    /** $ratifying hanya dipakai pengesahan hasil pemilihan. */
    public function close(Term $term, ?User $actor, bool $ratifying = false): Term
    {
        return DB::transaction(function () use ($term, $actor, $ratifying) {
            $term = Term::query()->lockForUpdate()->findOrFail($term->id);
            if (! in_array($term->status, ['aktif', 'pemilihan'], true)) {
                throw new DomainError('term_not_running', 'Periode ini tidak sedang berjalan.', 409);
            }
            if (! $ratifying) {
                $this->requireNoElection($term->organization_id);
            }

            $before = $term->attributesToArray();
            $term->update(['status' => 'selesai']);

            // Tutup penugasannya agar riwayat punya tanggal akhir.
            $last = min(EffectivePermissions::today(), $term->ends_on->toDateString());
            BoardAssignment::query()->where('term_id', $term->id)->where('status', 'aktif')->get()
                ->each(fn (BoardAssignment $a) => $a->update([
                    'status' => 'selesai', 'ends_on' => max($last, $a->starts_on->toDateString()),
                    'ended_by' => $actor?->id, 'end_reason' => 'Periode ditutup',
                ]));
            AuditLog::record($actor, 'term.closed', $term, $term->organization_id, $before);

            return $term;
        });
    }

    public function running(Organization $organization): ?Term
    {
        return Term::query()->where('organization_id', $organization->id)
            ->whereIn('status', ['aktif', 'pemilihan'])->first();
    }

    /** Periode yang sudah lewat tanggal ditutup dulu agar penggantinya bisa aktif. */
    public function closeExpired(Organization $organization, ?User $actor): void
    {
        $running = $this->running($organization);
        if ($running?->isExpired(EffectivePermissions::today())) {
            $this->close($running, $actor);
        }
    }

    /** Selama pemilihan berjalan, periode hanya berganti lewat pengesahan. */
    private function requireNoElection(int $organizationId): void
    {
        if (Election::openFor($organizationId)) {
            throw new DomainError('election_open', 'Pemilihan sedang berjalan; periode berganti lewat pengesahan.', 409);
        }
    }
}
