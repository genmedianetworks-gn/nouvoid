<?php

namespace App\Modules\Finance;

use App\Models\User;
use App\Modules\Finance\Models\ExpenseApproval;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Finance\Models\Votable;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Support\DomainError;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Voting pengurus inti, dipakai pengeluaran dan pembalikan. */
class ApprovalVoting
{
    public function __construct(private readonly FinanceAccess $access) {}

    /** Salinan aturan yang berlaku hari ini, disimpan di pengajuannya. */
    public function terms(int $amount): array
    {
        $threshold = RuleSetting::int('expense.extra_approval_threshold');

        return [
            'requires_unanimous' => $amount >= $threshold,
            'threshold_snapshot' => $threshold,
            'min_approvals' => RuleSetting::int('expense.min_approvals'),
            'voting_deadline_at' => now()->addHours(RuleSetting::int('expense.voting_hours')),
        ];
    }

    /** Penugasan inti yang berlaku hari ini; panggil di dalam transaksi pengajuan. */
    private function core(int $organizationId): Collection
    {
        return BoardAssignment::query()->effectiveOn(EffectivePermissions::today())
            ->where('board_assignments.organization_id', $organizationId)
            ->whereHas('position', fn ($q) => $q->where('level', 'inti'))
            // Penugasan yang hanya berlanjut karena pemilihan tidak ikut memutus pengeluaran.
            ->whereHas('term', fn ($q) => $q->where('status', 'aktif')->where('ends_on', '>=', EffectivePermissions::today()))
            ->with('memberProfile')->orderBy('id')->get();
    }

    public function freeze(Votable $request): void
    {
        $voters = $this->core($request->organization_id)->unique('member_profile_id');
        if ($voters->count() < $request->min_approvals) {
            throw new DomainError('not_enough_approvers', "Pengurus inti yang menjabat kurang dari {$request->min_approvals} orang.");
        }

        foreach ($voters as $assignment) {
            $request->approvals()->create([
                'board_assignment_id' => $assignment->id, 'member_profile_id' => $assignment->member_profile_id,
                'user_id' => $assignment->memberProfile->user_id,
            ]);
        }
    }

    /**
     * Penyetuju yang belum memilih dan masa jabatannya sudah berakhir: gugur.
     *
     * @return Collection<int, int> id baris approval
     */
    public function lapsed(Votable $request): Collection
    {
        $current = $this->core($request->organization_id)
            ->map(fn (BoardAssignment $a) => $a->member_profile_id.':'.$a->term_id);
        $approvals = $request->approvals()->whereNull('decision')->whereNull('excused_at')->get();
        $terms = BoardAssignment::query()->whereIn('id', $approvals->pluck('board_assignment_id'))->pluck('term_id', 'id');

        return $approvals->reject(fn (ExpenseApproval $a) => $current->contains($a->member_profile_id.':'.$terms[$a->board_assignment_id]))
            ->pluck('id');
    }

    /** @return array{approve: int, auto: int, reject: int, waiting: int} */
    public function tally(Votable $request): array
    {
        $approvals = $request->approvals()->get();
        $lapsed = $this->lapsed($request);

        return [
            'approve' => $approvals->where('decision', 'setuju')->where('source', 'aktif')->count(),
            'auto' => $approvals->where('source', 'otomatis')->count(),
            'reject' => $approvals->where('decision', 'tolak')->count(),
            'waiting' => $approvals->whereNull('decision')->whereNull('excused_at')->whereNotIn('id', $lapsed)->count(),
        ];
    }

    private function isPastDeadline(Votable $request): bool
    {
        return $request->voting_deadline_at !== null && now()->greaterThanOrEqualTo($request->voting_deadline_at);
    }

    /** Putuskan bila sudah bisa diputuskan. Aman dipanggil berulang. */
    public function resolve(Votable $request): void
    {
        DB::transaction(function () use ($request) {
            $request = $request->newQuery()->lockForUpdate()->findOrFail($request->getKey());
            if ($request->status !== 'diajukan') {
                return;
            }

            $tally = $this->tally($request);
            ['approve' => $yes, 'reject' => $no, 'waiting' => $waiting] = $tally;
            $minimum = $request->min_approvals;

            if ($request->requires_unanimous) {
                // Semua harus setuju sendiri; tidak ada tenggat yang menyetujui.
                if ($no > 0) {
                    $this->decide($request, 'ditolak', 'Satu suara tolak menggagalkan nominal ini.');
                } elseif ($yes + $waiting < $minimum) {
                    $this->decide($request, 'ditolak', 'Kuorum suara aktif tidak mungkin tercapai.');
                } elseif ($waiting === 0 && $yes >= $minimum) {
                    $this->decide($request, 'disetujui');
                }

                return;
            }

            if ($this->isPastDeadline($request)) {
                $lapsed = $this->lapsed($request);
                $request->approvals()->whereNull('decision')->whereNull('excused_at')->whereNotIn('id', $lapsed)
                    ->update(['decision' => 'setuju', 'source' => 'otomatis', 'decided_at' => $request->voting_deadline_at]);
                // Setuju otomatis hanya ikut melawan suara tolak, tidak ikut memenuhi minimal.
                match (true) {
                    $yes < $minimum => $this->decide($request, 'ditolak', 'Kuorum suara aktif tidak tercapai sampai tenggat.'),
                    $yes + $waiting > $no => $this->decide($request, 'disetujui'),
                    default => $this->decide($request, 'ditolak', 'Suara setuju tidak lebih banyak dari tolak.'),
                };
            } elseif ($yes >= $minimum && $yes > $no + $waiting) {
                $this->decide($request, 'disetujui');
            } elseif ($yes + $waiting < $minimum || $yes + $waiting <= $no) {
                $this->decide($request, 'ditolak', 'Suara yang tersisa tidak cukup untuk menyetujui.');
            }
        });
    }

    private function decide(Votable $request, string $status, ?string $reason = null): void
    {
        $before = $request->attributesToArray();
        $request->update(['status' => $status, 'decided_at' => now(), 'rejection_reason' => $reason]);
        $action = $status === 'disetujui' ? 'approved' : 'rejected';
        AuditLog::record(null, "{$request->auditPrefix()}.{$action}", $request, $request->organization_id, $before);
    }

    public function vote(User $user, Votable $request, string $decision, ?string $reason): Votable
    {
        // Tenggat diselesaikan dulu, di transaksi sendiri, agar tidak ikut batal bila suara ditolak.
        $this->resolve($request);

        return DB::transaction(function () use ($user, $request, $decision, $reason) {
            $request = $request->newQuery()->lockForUpdate()->findOrFail($request->getKey());
            $approval = $this->approvalFor($user, $request);
            if ($approval?->source === 'aktif') {
                throw new DomainError('already_voted', 'Anda sudah memberi suara.', 409);
            }
            if ($request->status !== 'diajukan' || (! $request->requires_unanimous && $this->isPastDeadline($request))) {
                throw new DomainError('voting_closed', 'Voting sudah ditutup.', 409);
            }
            if ($approval === null || ! $this->access->isOfficer($user, $request->organization)) {
                throw new DomainError('not_an_approver', 'Anda bukan penyetuju pengajuan ini.', 403);
            }
            if ($approval->excused_at !== null) {
                throw new DomainError('approver_excused', 'Anda ditandai berhalangan.', 403);
            }
            if ($this->lapsed($request)->contains($approval->id)) {
                throw new DomainError('approver_lapsed', 'Masa jabatan yang memberi hak suara sudah berakhir.', 403);
            }

            $before = $approval->attributesToArray();
            $approval->update(['decision' => $decision, 'source' => 'aktif', 'reason' => $reason, 'decided_at' => now()]);
            AuditLog::record($user, "{$request->auditPrefix()}.voted", $approval, $request->organization_id, $before);
            $this->resolve($request);

            return $request->refresh();
        });
    }

    public function approvalFor(User $user, Votable $request): ?ExpenseApproval
    {
        return $request->approvals()->where('user_id', $user->id)->first();
    }

    /** Ketua menandai penyetuju yang tidak bisa memberi suara; hanya untuk yang butuh semua suara. */
    public function excuse(User $head, Votable $request, ExpenseApproval $approval, string $reason): Votable
    {
        return DB::transaction(function () use ($head, $request, $approval, $reason) {
            $request = $request->newQuery()->lockForUpdate()->findOrFail($request->getKey());
            if (! $this->access->isHead($head, $request->organization) || $approval->user_id === $head->id) {
                throw new DomainError('forbidden', 'Hanya ketua yang boleh menandai pengurus lain berhalangan.', 403);
            }
            if (! $request->requires_unanimous) {
                throw new DomainError('excuse_not_applicable', 'Hanya untuk nominal yang butuh semua suara.');
            }
            $approval = $request->approvals()->lockForUpdate()->findOrFail($approval->id);
            if ($request->status !== 'diajukan' || $approval->decision !== null || $approval->excused_at !== null) {
                throw new DomainError('voting_closed', 'Suara ini tidak bisa ditandai lagi.', 409);
            }

            $before = $approval->attributesToArray();
            $approval->update(['excused_at' => now(), 'excused_reason' => $reason, 'excused_by' => $head->id]);
            AuditLog::record($head, "{$request->auditPrefix()}.approver_excused", $approval, $request->organization_id, $before);
            $this->resolve($request);

            return $request->refresh();
        });
    }
}
