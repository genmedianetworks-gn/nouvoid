<?php

namespace App\Modules\Governance\Elections\Actions;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Elections\Models\CommitteeMember;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionPosition;
use App\Modules\Governance\InterimRights;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Documents\OrgDocument;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Membuat pemilihan, membentuk panitia, dan membuka pendaftaran. */
class Setup extends Guard
{
    public static function requireElectable(Organization $organization): void
    {
        if ($organization->type === OrganizationType::Chapter) {
            throw new DomainError('not_electable_level', 'Pemilihan pengurus chapter tidak dikelola aplikasi.');
        }
    }

    public function create(User $actor, Organization $organization, array $data): Election
    {
        self::requireElectable($organization);
        abort_unless($this->access->canOrganize($actor, $organization), 403);

        return DB::transaction(function () use ($actor, $organization, $data) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            if (Election::query()->where('organization_id', $organization->id)->where('status', '!=', 'disahkan')->exists()) {
                throw new DomainError('election_open', 'Masih ada pemilihan yang berjalan.', 409);
            }
            $schedule = $this->schedule($data);
            $election = Election::query()->create($schedule + [
                'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
                'forum' => $organization->type === OrganizationType::National ? 'munas' : 'musda',
                'target_term_id' => $this->targetTerm($organization, $data, $actor)->id, 'status' => 'draf',
                'created_by' => $actor->id,
            ]);
            $this->positions($election, $data['position_ids'] ?? null);
            AuditLog::record($actor, 'election.created', $election, $organization->id);

            return $election;
        });
    }

    public function update(User $actor, Election $election, array $data): Election
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election, $data) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'draf', 'pendaftaran');
            $current = $election->only(['registration_opens_at', 'registration_closes_at', 'voting_starts_at', 'voting_ends_at']);
            $schedule = $this->schedule($data + array_map(fn ($moment) => $moment->toIso8601String(), $current));
            if (isset($data['position_ids'])) {
                $this->requireStatus($election, 'draf');
                ElectionPosition::query()->where('election_id', $election->id)->delete();
                $this->positions($election, $data['position_ids']);
            }

            return $this->save($actor, $election, 'election.updated', $schedule);
        });
    }

    public function delete(User $actor, Election $election): void
    {
        abort_unless($this->access->canOrganize($actor, $election->organization), 403);
        DB::transaction(function () use ($actor, $election) {
            $election = $this->lock($election);
            $this->requireStatus($election, 'draf');
            if ($election->root_election_id !== null) {
                throw new DomainError('invalid_transition', 'Pemilihan lanjutan tidak bisa dihapus.', 409);
            }
            AuditLog::record($actor, 'election.deleted', $election, $election->organization_id, $election->attributesToArray());
            CommitteeMember::query()->where('election_id', $election->id)->delete();
            ElectionPosition::query()->where('election_id', $election->id)->delete();
            $election->delete();
        });
    }

    /** @param  array<int, array{member_number: string, role: string}>  $members */
    public function formCommittee(User $actor, Election $election, array $members, ?int $documentId): Election
    {
        abort_unless($election->root_election_id === null && $this->access->canOrganize($actor, $election->organization), 403);

        return DB::transaction(function () use ($actor, $election, $members, $documentId) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            // Panitia munas tidak diganti lagi sesudah pemungutan dibuka; panitia musda boleh sampai disahkan.
            $this->requireStatus($election, ...($election->forum === 'musda'
                ? ['draf', 'pendaftaran', 'voting', 'selesai'] : ['draf', 'pendaftaran']));
            $organization = $election->organization;
            $national = Organization::national();
            $document = OrgDocument::query()->where('type', 'sk')->where('status', 'berlaku')
                ->whereIn('organization_id', [$organization->id, $national->id])->find($documentId);
            if ($document === null) {
                throw new DomainError('sk_required', 'Panitia wajib dibentuk dengan SK yang sudah berlaku.');
            }
            $roles = array_column($members, 'role');
            if (count($members) < 2 || count(array_keys($roles, 'ketua', true)) !== 1
                || count(array_unique(array_map('mb_strtoupper', array_column($members, 'member_number')))) !== count($members)) {
                throw new DomainError('invalid_committee', 'Panitia minimal dua orang berbeda dengan tepat satu ketua.');
            }

            $before = CommitteeMember::query()->where('election_id', $election->id)->get()->toArray();
            CommitteeMember::query()->where('election_id', $election->id)->delete();
            foreach ($members as $row) {
                CommitteeMember::query()->create([
                    'election_id' => $election->id, 'member_profile_id' => $this->committeeCandidate($election, $row['member_number'])->id,
                    'role' => $row['role'], 'appointed_by' => $actor->id, 'sk_document_id' => $document->id,
                ]);
            }
            AuditLog::record($actor, 'election.committee_formed', $election, $organization->id, ['committee' => $before]);

            return $election;
        });
    }

    public function openRegistration(User $actor, Election $election): Election
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election) {
            $election = $this->lock($election);
            $this->requireNotHeld($election);
            $this->requireStatus($election, 'draf');

            return $this->save($actor, $election, 'election.registration_opened', ['status' => 'pendaftaran']);
        });
    }

    /** Musda dilanjutkan sesudah munas disahkan, dengan jadwal tutup yang baru. */
    public function resume(User $actor, Election $election, array $data): Election
    {
        $this->requireCommittee($actor, $election);

        return DB::transaction(function () use ($actor, $election, $data) {
            $election = $this->lock($election);
            if ($election->held_at === null) {
                throw new DomainError('invalid_transition', 'Musda ini tidak sedang dihentikan.', 409);
            }
            $handover = app(InterimRights::class);
            $blocking = Election::query()->where('forum', 'munas')->whereNull('root_election_id')->where('status', '!=', 'disahkan')
                ->get()->contains(fn (Election $munas) => $handover->handedOver($munas->id));
            if ($blocking) {
                $this->requireNotHeld($election);
            }

            $changes = ['held_at' => null];
            $field = match ($election->status) {
                'draf', 'pendaftaran' => 'registration_closes_at',
                'voting' => 'voting_ends_at',
                default => null,
            };
            if ($field !== null) {
                $moment = isset($data[$field]) ? CarbonImmutable::parse($data[$field])->utc() : null;
                if ($moment === null || $moment->lessThanOrEqualTo(now())) {
                    throw new DomainError('invalid_schedule', 'Isi jadwal tutup yang baru.');
                }
                $changes[$field] = $moment;
                if ($field === 'registration_closes_at') {
                    $starts = CarbonImmutable::parse($data['voting_starts_at'] ?? $moment->addDay());
                    $ends = CarbonImmutable::parse($data['voting_ends_at'] ?? $starts->addDay());
                    $changes += ['voting_starts_at' => $starts->utc(), 'voting_ends_at' => $ends->utc()];
                }
            }
            // Masa sanggah yang terpotong diulang penuh.
            if ($election->finalized_at !== null && $election->dispute_closes_at?->greaterThan($election->held_at)) {
                $changes['dispute_closes_at'] = Results::disputeClosesAt();
            }

            return $this->save($actor, $election, 'election.resumed', $changes);
        });
    }

    private function schedule(array $data): array
    {
        $moments = [];
        foreach (['registration_opens_at', 'registration_closes_at', 'voting_starts_at', 'voting_ends_at'] as $field) {
            $moments[$field] = CarbonImmutable::parse($data[$field])->utc();
        }
        if (! ($moments['registration_opens_at']->lessThan($moments['registration_closes_at'])
            && $moments['registration_closes_at']->lessThanOrEqualTo($moments['voting_starts_at'])
            && $moments['voting_starts_at']->lessThan($moments['voting_ends_at']))) {
            throw new DomainError('invalid_schedule', 'Urutan jadwal: pendaftaran dibuka, ditutup, pemungutan mulai, lalu selesai.');
        }

        return $moments;
    }

    private function targetTerm(Organization $organization, array $data, User $actor): Term
    {
        if (isset($data['target_term_id'])) {
            $term = Term::query()->where('organization_id', $organization->id)->where('status', 'draf')->find($data['target_term_id']);
            if ($term === null || BoardAssignment::query()->where('term_id', $term->id)->exists()
                || $term->isExpired(EffectivePermissions::today())) {
                throw new DomainError('invalid_target_term', 'Periode tujuan harus periode draf tanpa penugasan.');
            }

            return $term;
        }

        $term = Term::query()->create($data['target_term'] + ['organization_id' => $organization->id, 'status' => 'draf']);
        AuditLog::record($actor, 'term.created', $term, $organization->id);

        return $term;
    }

    /** Jabatan inti di luar dewan pengawas; isian awalnya ketua. */
    private function positions(Election $election, ?array $ids): void
    {
        $query = Position::query()->where('organization_id', $election->organization_id)->where('status', 'aktif')
            ->where('level', 'inti');
        $positions = $ids === null ? $query->where('is_head', true)->get() : $query->whereIn('id', $ids)->orderBy('id')->get();
        if ($positions->isEmpty() || ($ids !== null && $positions->count() !== count(array_unique($ids)))) {
            throw new DomainError('invalid_position', 'Pilih jabatan inti yang aktif di organisasi ini.');
        }
        foreach ($positions as $position) {
            ElectionPosition::query()->create([
                'election_id' => $election->id, 'organization_id' => $election->organization_id,
                'position_id' => $position->id, 'is_head' => $position->is_head, 'state' => 'menunggu',
            ]);
        }
    }

    private function committeeCandidate(Election $election, string $memberNumber): MemberProfile
    {
        $member = MemberProfile::query()->whereRaw('upper(member_number) = upper(?)', [$memberNumber])
            ->where('status', MemberStatus::Active)->with('activeMembership.organization')->first();
        $home = $member?->activeMembership?->organization;
        $inArea = $member !== null && ($election->forum === 'munas' || $home?->parent_id === $election->organization_id);

        if (! $inArea || Candidate::query()->whereIn('election_id', $election->chain()->select('id'))
            ->where('member_profile_id', $member->id)->exists()) {
            throw new DomainError('committee_member_conflict', 'Anggota tidak bisa duduk di panitia pemilihan ini.');
        }

        return $member;
    }
}
