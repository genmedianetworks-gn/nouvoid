<?php

namespace App\Modules\Governance\Elections\Actions;

use App\Models\User;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\CommitteeMember;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionPosition;
use App\Modules\Governance\Elections\Models\TermLimit;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Enums\MemberType;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

/** Calon dimasukkan panitia, menyatakan bersedia sendiri, lalu diperiksa anggota panitia lain. */
class Candidates extends Guard
{
    public function nominate(User $actor, Election $election, array $data): Candidate
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election, $data) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireRegistration($election);
            ElectionPosition::query()->where('election_id', $election->id)->where('position_id', $data['position_id'])->first()
                ?? throw new DomainError('invalid_position', 'Jabatan ini tidak dipilih dalam pemilihan ini.');

            $member = MemberProfile::query()->whereRaw('upper(member_number) = upper(?)', [$data['member_number']])->first();
            $chapter = $this->requireEligible($election, $member, (int) $data['position_id']);
            if (Candidate::query()->where('election_id', $election->id)->where('member_profile_id', $member->id)->exists()) {
                throw new DomainError('already_candidate', 'Anggota ini sudah dicalonkan.', 409);
            }

            $candidate = Candidate::query()->create([
                'election_id' => $election->id, 'position_id' => $data['position_id'], 'member_profile_id' => $member->id,
                'chapter_id' => $chapter->id, 'vision' => $data['vision'], 'mission' => $data['mission'],
                'status' => 'terdaftar', 'screening_status' => 'menunggu', 'nominated_by' => $actor->id,
            ]);
            AuditLog::record($actor, 'election.candidate_nominated', $candidate, $election->organization_id);

            return $candidate;
        });
    }

    public function consent(User $actor, Candidate $candidate, bool $willing): Candidate
    {
        abort_unless($candidate->member->user_id === $actor->id, 403);

        return DB::transaction(function () use ($actor, $candidate, $willing) {
            $election = $this->lock($candidate->election);
            $this->requireNotHeld($election);
            $candidate = Candidate::query()->lockForUpdate()->findOrFail($candidate->id);
            if (! in_array($election->status, ['draf', 'pendaftaran'], true) || $candidate->screening_status !== 'menunggu') {
                throw new DomainError('consent_closed', 'Pernyataan bersedia sudah tidak bisa diubah.', 409);
            }
            $before = $candidate->attributesToArray();
            $candidate->update(['consented_at' => $willing ? now() : null, 'declined_at' => $willing ? null : now()]);
            AuditLog::record($actor, 'election.candidate_consent', $candidate, $election->organization_id, $before);

            return $candidate;
        });
    }

    public function screen(User $actor, Candidate $candidate, bool $pass, ?string $reason): Candidate
    {
        $this->requireCommittee($actor, $candidate->election);

        return DB::transaction(function () use ($actor, $candidate, $pass, $reason) {
            $election = $this->lock($candidate->election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'pendaftaran');
            $candidate = Candidate::query()->lockForUpdate()->findOrFail($candidate->id);
            if ($candidate->nominated_by === $actor->id) {
                throw new DomainError('screener_is_nominator', 'Calon diperiksa anggota panitia yang tidak memasukkannya.', 403);
            }
            if (! $pass && trim((string) $reason) === '') {
                throw new DomainError('reason_required', 'Isi alasan tidak lolos.');
            }
            if ($pass) {
                if ($candidate->consented_at === null) {
                    throw new DomainError('consent_required', 'Calon belum menyatakan bersedia.', 409);
                }
                $this->requireEligible($election, $candidate->member, $candidate->position_id);
            }
            $before = $candidate->attributesToArray();
            $candidate->update([
                'screening_status' => $pass ? 'lolos' : 'tidak_lolos', 'screening_note' => $reason,
                'screened_by' => $actor->id, 'screened_at' => now(),
            ]);
            AuditLog::record($actor, 'election.candidate_screened', $candidate, $election->organization_id, $before);

            return $candidate;
        });
    }

    private function requireRegistration(Election $election): void
    {
        if ($election->status !== 'pendaftaran' || now()->lessThan($election->registration_opens_at)
            || now()->greaterThan($election->registration_closes_at)) {
            throw new DomainError('registration_closed', 'Di luar jadwal pendaftaran kandidat.', 409);
        }
    }

    /** Anggota chapter aktif dari chapter terdaftar di wilayah pemilihan, bukan panitia, belum mencapai batas periode. */
    private function requireEligible(Election $election, ?MemberProfile $member, int $positionId): Organization
    {
        $chapter = $member?->activeMembership()->first()?->organization;
        $eligible = $member !== null && $member->status === MemberStatus::Active && $member->type !== MemberType::Privater
            && $chapter !== null && $chapter->status === OrganizationStatus::Active
            && ($election->forum === 'munas' || $chapter->parent_id === $election->organization_id)
            && ! CommitteeMember::query()->where('election_id', $election->rootId())->where('member_profile_id', $member->id)->exists();
        if (! $eligible) {
            throw new DomainError('candidate_not_eligible', 'Anggota ini tidak memenuhi syarat calon.');
        }
        if ($this->consecutiveTerms($election, $member->id, $positionId) >= TermLimit::max($election->organization_type)) {
            throw new DomainError('term_limit_reached', 'Anggota sudah mencapai batas periode untuk jabatan ini.');
        }

        return $chapter;
    }

    /** Periode berturut-turut terakhir pada jabatan itu, dari riwayat penugasan. */
    private function consecutiveTerms(Election $election, int $memberId, int $positionId): int
    {
        $count = 0;
        $terms = Term::query()->where('organization_id', $election->organization_id)->where('status', '!=', 'draf')
            ->orderByDesc('starts_on')->pluck('id');
        $held = BoardAssignment::query()->where('member_profile_id', $memberId)->where('position_id', $positionId)->pluck('term_id');
        foreach ($terms as $id) {
            if (! $held->contains($id)) {
                break;
            }
            $count++;
        }

        return $count;
    }
}
