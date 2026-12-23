<?php

namespace App\Modules\Governance\Actions;

use App\Models\User;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Role;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class BoardService
{
    public function __construct(
        private readonly EffectivePermissions $permissions,
        private readonly TermService $terms,
    ) {}

    /** Mengakui ketua; bila belum ada periode berjalan atau jabatan ketua, sekaligus dibuat. */
    public function appointHead(Organization $organization, array $data, User $actor): BoardAssignment
    {
        return DB::transaction(function () use ($organization, $data, $actor) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $this->requireRunning($organization);
            $today = EffectivePermissions::today();

            $this->terms->closeExpired($organization, $actor);
            $term = $this->terms->running($organization) ?? $this->openTerm($organization, $data['term'] ?? null, $actor);
            if ($term->status !== 'aktif') {
                throw new DomainError('term_closed', 'Periode ini tidak menerima penugasan.', 409);
            }
            $startsOn = max($today, $term->starts_on->toDateString());

            if (BoardAssignment::query()->where('term_id', $term->id)->where('is_head', true)->where('status', 'aktif')->exists()) {
                throw new DomainError('head_exists', 'Periode ini sudah punya ketua. Akhiri dulu penugasannya.', 409);
            }

            $position = $this->headPosition($organization, $data['position_name'] ?? 'Ketua', $actor);

            $member = $this->eligible($data['member_number'], $organization);
            $this->requireSeparation($term, $position, $member);

            return $this->record($term, $position, $member, $startsOn, $data, $actor);
        });
    }

    public function assign(Term $term, array $data, User $actor): BoardAssignment
    {
        return DB::transaction(function () use ($term, $data, $actor) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($term->organization_id);
            $term = Term::query()->lockForUpdate()->findOrFail($term->id);
            $this->requireRunning($organization);

            if (Election::query()->where('target_term_id', $term->id)->where('status', '!=', 'disahkan')->exists()) {
                throw new DomainError('term_reserved', 'Periode tujuan diisi lewat pengesahan pemilihan.', 409);
            }

            $position = Position::query()->where('organization_id', $organization->id)
                ->where('status', 'aktif')->find($data['position_id'])
                ?? throw new DomainError('invalid_position', 'Jabatan tidak ada di organisasi ini atau tidak aktif.');
            if ($position->is_head) {
                throw new DomainError('head_position_reserved', 'Ketua diangkat lewat pengakuan ketua.');
            }
            // Dewan pengawas tetap bisa diisi selama pemilihan agar sengketa selalu ada peninjaunya.
            $supervising = $position->isSupervisory() && in_array($term->status, ['aktif', 'pemilihan'], true)
                && Election::openFor($organization->id);
            if (! $supervising && (! in_array($term->status, ['draf', 'aktif'], true) || $term->isExpired(EffectivePermissions::today()))) {
                throw new DomainError('term_closed', 'Periode ini tidak menerima penugasan.', 409);
            }

            $startsOn = $data['starts_on'] ?? max(EffectivePermissions::today(), $term->starts_on->toDateString());
            if ($startsOn < $term->starts_on->toDateString() || (! $supervising && $startsOn > $term->ends_on->toDateString())) {
                throw new DomainError('invalid_date', 'Tanggal mulai di luar periode.');
            }

            $member = $this->eligible($data['member_number'], $organization);
            if (BoardAssignment::query()->where(['term_id' => $term->id, 'position_id' => $position->id, 'member_profile_id' => $member->id, 'status' => 'aktif'])->exists()) {
                throw new DomainError('already_assigned', 'Anggota sudah memegang jabatan ini.', 409);
            }
            $this->requireSeparation($term, $position, $member);

            return $this->record($term, $position, $member, $startsOn, $data, $actor);
        });
    }

    /** Pengganti antar waktu: penugasan lama diakhiri, penugasan baru dibuat. Keduanya tetap tersimpan. */
    public function replace(BoardAssignment $assignment, array $data, User $actor): BoardAssignment
    {
        return DB::transaction(function () use ($assignment, $data, $actor) {
            $organization = Organization::query()->lockForUpdate()->findOrFail($assignment->organization_id);
            $this->requireRunning($organization);
            if ($assignment->is_head && $organization->type === OrganizationType::Chapter) {
                throw new DomainError('use_head_claim', 'Ketua chapter diganti lewat klaim pengakuan ketua.', 409);
            }

            $old = BoardAssignment::query()->findOrFail($assignment->id);
            $term = Term::query()->lockForUpdate()->findOrFail($old->term_id);
            if ($term->status !== 'aktif' || $term->isExpired(EffectivePermissions::today())) {
                throw new DomainError('term_closed', 'Periode ini tidak menerima penugasan.', 409);
            }
            $member = $this->eligible($data['member_number'], $organization);
            if ($member->id === $old->member_profile_id) {
                throw new DomainError('already_assigned', 'Penggantinya harus orang lain.', 409);
            }

            $this->end($old, $data['reason'], $actor);
            $position = $old->position;
            $this->requireSeparation($term, $position, $member);
            if (BoardAssignment::query()->where(['term_id' => $term->id, 'position_id' => $position->id, 'member_profile_id' => $member->id, 'status' => 'aktif'])->exists()) {
                throw new DomainError('already_assigned', 'Anggota sudah memegang jabatan ini.', 409);
            }

            return $this->record($term, $position, $member, max(EffectivePermissions::today(), $term->starts_on->toDateString()),
                ['mandate_basis' => $data['mandate_basis'] ?? null, 'replaces_assignment_id' => $old->id], $actor);
        });
    }

    public function end(BoardAssignment $assignment, ?string $reason, User $actor): BoardAssignment
    {
        return DB::transaction(function () use ($assignment, $reason, $actor) {
            $assignment = BoardAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            if ($assignment->status !== 'aktif') {
                throw new DomainError('assignment_ended', 'Penugasan ini sudah berakhir.', 409);
            }

            $before = $assignment->attributesToArray();
            $assignment->update([
                'status' => 'selesai', 'end_reason' => $reason, 'ended_by' => $actor->id,
                'ends_on' => max(EffectivePermissions::today(), $assignment->starts_on->toDateString()),
            ]);
            AuditLog::record($actor, 'assignment.ended', $assignment, $assignment->organization_id, $before);

            return $assignment;
        });
    }

    private function record(Term $term, Position $position, MemberProfile $member, string $startsOn, array $data, User $actor): BoardAssignment
    {
        $assignment = BoardAssignment::query()->create([
            'organization_id' => $term->organization_id, 'term_id' => $term->id,
            'position_id' => $position->id, 'is_head' => $position->is_head,
            'member_profile_id' => $member->id, 'starts_on' => $startsOn, 'status' => 'aktif',
            'mandate_basis' => $data['mandate_basis'] ?? null, 'created_by' => $actor->id,
            'replaces_assignment_id' => $data['replaces_assignment_id'] ?? null,
        ]);
        AuditLog::record($actor, 'assignment.created', $assignment, $term->organization_id);

        return $assignment;
    }

    /** Dewan pengawas dan pengurus harian tidak dirangkap dalam satu periode. */
    private function requireSeparation(Term $term, Position $position, MemberProfile $member): void
    {
        $held = BoardAssignment::query()->where('term_id', $term->id)->where('member_profile_id', $member->id)
            ->where('status', 'aktif')->with('position.unit')->get();
        if ($held->contains(fn (BoardAssignment $a) => $a->position->isSupervisory() !== $position->isSupervisory())) {
            throw new DomainError('supervisory_conflict', 'Dewan pengawas tidak boleh merangkap pengurus harian.', 409);
        }
    }

    private function openTerm(Organization $organization, ?array $data, User $actor): Term
    {
        if ($data === null) {
            throw new DomainError('term_required', 'Belum ada periode aktif; kirim data periodenya.');
        }
        if ($data['starts_on'] > EffectivePermissions::today()) {
            throw new DomainError('invalid_date', 'Periode ketua harus sudah dimulai.');
        }

        return $this->terms->activate($this->terms->create($organization, $data, $actor), $actor);
    }

    private function headPosition(Organization $organization, string $name, User $actor): Position
    {
        $existing = Position::query()->where('organization_id', $organization->id)
            ->where('is_head', true)->where('status', 'aktif')->orderBy('id')->first();
        if ($existing) {
            return $existing;
        }

        $taken = Position::query()->where('organization_id', $organization->id)->whereNull('org_unit_id')
            ->whereRaw('lower(name) = lower(?)', [$name])->exists();
        if ($taken) {
            throw new DomainError('position_name_taken', 'Nama jabatan ketua sudah dipakai; pilih nama lain.', 409);
        }

        $position = Position::query()->create([
            'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
            'name' => $name, 'level' => 'inti',
            'role_id' => Role::query()->where('organization_type', $organization->type->value)->where('is_head', true)->sole()->id,
            'is_head' => true,
        ]);
        AuditLog::record($actor, 'position.created', $position, $organization->id);

        return $position;
    }

    private function requireRunning(Organization $organization): void
    {
        if (! $this->permissions->isRunning($organization)) {
            throw new DomainError('organization_not_running', 'Organisasi sedang tidak berjalan.', 409);
        }
    }

    /** Nomor tak dikenal dan anggota di luar wilayah dijawab sama, agar nomor tidak bisa ditebak-tebak. */
    private function eligible(string $memberNumber, Organization $organization): MemberProfile
    {
        $member = MemberProfile::query()->whereRaw('upper(member_number) = upper(?)', [$memberNumber])
            ->where('status', MemberStatus::Active)->with('activeMembership.organization')->first();
        $home = $member?->activeMembership?->organization;

        $eligible = $member !== null && match ($organization->type) {
            OrganizationType::National => true,
            OrganizationType::Regional => $home?->parent_id === $organization->id,
            OrganizationType::Chapter => $home?->id === $organization->id,
        };

        if (! $eligible) {
            throw new DomainError('member_not_eligible', 'Anggota tidak ditemukan atau bukan anggota aktif di wilayah ini.');
        }

        return $member;
    }
}
