<?php

namespace App\Modules\Governance\Actions;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\ChapterHeadClaim;
use App\Modules\Governance\Models\Decision;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use App\Support\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Pengakuan administratif ketua chapter: diajukan anggota terpilih, diperiksa regional, dimoderasi pusat.
 * Penugasan ketua baru dibuat setelah keduanya setuju, jadi sebelum itu tidak ada izin ketua.
 */
class HeadClaims
{
    public function __construct(
        private readonly EffectivePermissions $permissions,
        private readonly TermService $terms,
        private readonly BoardService $board,
        private readonly Decisions $decisions,
    ) {}

    public function submit(User $user, Organization $chapter, array $data, ?UploadedFile $evidence): ChapterHeadClaim
    {
        return DB::transaction(function () use ($user, $chapter, $data, $evidence) {
            $chapter = Organization::query()->lockForUpdate()->findOrFail($chapter->id);
            if ($chapter->type !== OrganizationType::Chapter) {
                throw new DomainError('not_a_chapter', 'Pengakuan ketua hanya untuk chapter.');
            }
            if (! $this->permissions->isRunning($chapter)) {
                throw new DomainError('organization_not_running', 'Organisasi sedang tidak berjalan.', 409);
            }

            $member = $user->memberProfile()->first();
            abort_unless($member?->status === MemberStatus::Active
                && $member->activeMembership()->value('organization_id') === $chapter->id, 403);

            $today = EffectivePermissions::today();
            if ($data['term_starts_on'] > $today || $data['term_ends_on'] < $today) {
                throw new DomainError('invalid_date', 'Periode ketua harus sudah dimulai dan belum berakhir.');
            }
            if (ChapterHeadClaim::query()->where('organization_id', $chapter->id)->whereIn('status', ChapterHeadClaim::OPEN)->exists()) {
                throw new DomainError('claim_open', 'Masih ada klaim ketua yang sedang diperiksa.', 409);
            }
            if (BoardAssignment::query()->effectiveOn($today)->where('organization_id', $chapter->id)
                ->where('is_head', true)->where('member_profile_id', $member->id)->exists()) {
                throw new DomainError('already_head', 'Anda sudah tercatat sebagai ketua chapter ini.', 409);
            }

            $file = $evidence ? PrivateFiles::store($evidence, 'head-claims') : null;
            $claim = ChapterHeadClaim::query()->create([
                'organization_id' => $chapter->id, 'regional_id' => $chapter->parent_id, 'applicant_user_id' => $user->id,
                'member_profile_id' => $member->id, 'mandate_basis' => $data['mandate_basis'],
                'evidence_disk' => $file['disk'] ?? null, 'evidence_path' => $file['path'] ?? null,
                'term_name' => $data['term_name'], 'term_starts_on' => $data['term_starts_on'],
                'term_ends_on' => $data['term_ends_on'], 'status' => 'screening',
            ]);
            AuditLog::record($user, 'head_claim.submitted', $claim, $chapter->id);

            return $claim;
        });
    }

    /** Langkah regional. */
    public function screen(User $actor, ChapterHeadClaim $claim, bool $approve, ?string $reason): ChapterHeadClaim
    {
        return DB::transaction(function () use ($actor, $claim, $approve, $reason) {
            $claim = $this->lock($actor, $claim, 'screening');
            $by = ['screened_by' => $actor->id, 'screened_at' => now()];

            return $approve
                ? $this->change($claim, $actor, 'head_claim.screened', $by + ['status' => 'moderasi'])
                : $this->reject($claim, $actor, $reason, $by, $claim->regional, 'regional');
        });
    }

    /** Moderasi pusat; persetujuan di sini yang mengaktifkan ketua. */
    public function moderate(User $actor, ChapterHeadClaim $claim, bool $approve, ?string $reason): ChapterHeadClaim
    {
        return DB::transaction(function () use ($actor, $claim, $approve, $reason) {
            $claim = $this->lock($actor, $claim, 'moderasi');
            $by = ['moderated_by' => $actor->id, 'moderated_at' => now()];
            if (! $approve) {
                return $this->reject($claim, $actor, $reason, $by, Organization::national(), 'nasional');
            }

            $assignment = $this->appoint($actor, $claim);

            return $this->change($claim, $actor, 'head_claim.approved', $by + ['status' => 'disetujui', 'assignment_id' => $assignment->id]);
        });
    }

    public function cancel(User $user, ChapterHeadClaim $claim): ChapterHeadClaim
    {
        return DB::transaction(function () use ($user, $claim) {
            $claim = ChapterHeadClaim::query()->lockForUpdate()->findOrFail($claim->id);
            abort_unless($claim->applicant_user_id === $user->id, 404);
            if (! in_array($claim->status, ChapterHeadClaim::OPEN, true)) {
                throw new DomainError('claim_not_reviewable', 'Klaim ini sudah selesai.', 409);
            }

            return $this->change($claim, $user, 'head_claim.cancelled', ['status' => 'dibatalkan']);
        });
    }

    /** Banding dikabulkan: klaim kembali ke tahap yang menolaknya untuk diputus ulang. Di dalam transaksi. */
    public function reopen(Decision $decision, User $reviewer): ChapterHeadClaim
    {
        $claim = ChapterHeadClaim::query()->lockForUpdate()->findOrFail($decision->subject_id);
        if ($claim->status !== 'ditolak') {
            throw new DomainError('claim_not_reviewable', 'Klaim ini tidak sedang ditolak.', 409);
        }
        if (ChapterHeadClaim::query()->where('organization_id', $claim->organization_id)->whereIn('status', ChapterHeadClaim::OPEN)->exists()) {
            throw new DomainError('claim_open', 'Ada klaim lain yang sedang diperiksa untuk chapter ini.', 409);
        }

        return $this->change($claim, $reviewer, 'head_claim.reopened', [
            'status' => $decision->decider_level === 'regional' ? 'screening' : 'moderasi', 'rejection_reason' => null,
        ]);
    }

    private function lock(User $actor, ChapterHeadClaim $claim, string $status): ChapterHeadClaim
    {
        $claim = ChapterHeadClaim::query()->lockForUpdate()->findOrFail($claim->id);
        if ($claim->status !== $status) {
            throw new DomainError('claim_not_reviewable', 'Klaim ini tidak bisa diproses pada tahap sekarang.', 409);
        }
        if ($claim->applicant_user_id === $actor->id) {
            throw new DomainError('self_review', 'Klaim sendiri harus diperiksa orang lain.', 403);
        }

        return $claim;
    }

    private function reject(ChapterHeadClaim $claim, User $actor, ?string $reason, array $by, Organization $issuer, string $level): ChapterHeadClaim
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new DomainError('reason_required', 'Penolakan wajib disertai alasan.');
        }

        $claim = $this->change($claim, $actor, 'head_claim.rejected', $by + ['status' => 'ditolak', 'rejection_reason' => $reason]);
        $this->decisions->store($actor, [
            'type' => 'penolakan_ketua', 'organization_id' => $issuer->id, 'decider_level' => $level,
            'subject_type' => $claim->getTable(), 'subject_id' => $claim->id,
            'subject_label' => 'Pengakuan ketua '.$claim->organization->name,
            'affected_user_id' => $claim->applicant_user_id, 'basis' => $reason,
        ]);

        return $claim;
    }

    private function appoint(User $actor, ChapterHeadClaim $claim): BoardAssignment
    {
        $chapter = Organization::query()->lockForUpdate()->findOrFail($claim->organization_id);
        $this->terms->closeExpired($chapter, $actor);
        $term = $this->terms->running($chapter);
        $today = EffectivePermissions::today();

        // Ketua lama yang masih tercatat diakhiri sebagai pergantian antar waktu.
        $old = $term === null ? null : BoardAssignment::query()->where('term_id', $term->id)
            ->where('is_head', true)->where('status', 'aktif')->first();
        if ($old !== null) {
            $this->board->end($old, 'Diganti lewat pengakuan ketua', $actor);
        }

        if ($claim->term_ends_on->toDateString() < $today) {
            throw new DomainError('invalid_date', 'Periode pada klaim ini sudah berakhir.', 409);
        }

        return $this->board->appointHead($chapter, [
            'member_number' => $claim->memberProfile->member_number,
            'mandate_basis' => $claim->mandate_basis,
            'term' => [
                'name' => $claim->term_name, 'starts_on' => $claim->term_starts_on->toDateString(),
                'ends_on' => $claim->term_ends_on->toDateString(),
            ],
            'replaces_assignment_id' => $old?->id,
        ], $actor);
    }

    private function change(ChapterHeadClaim $claim, User $actor, string $action, array $changes): ChapterHeadClaim
    {
        $before = $claim->attributesToArray();
        $claim->update($changes);
        AuditLog::record($actor, $action, $claim, $claim->organization_id, $before);

        return $claim;
    }
}
