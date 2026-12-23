<?php

namespace App\Modules\Governance\Models;

use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as Query;

#[Fillable([
    'organization_id', 'term_id', 'position_id', 'is_head', 'member_profile_id', 'starts_on',
    'ends_on', 'status', 'mandate_basis', 'end_reason', 'created_by', 'ended_by', 'replaces_assignment_id', 'election_id',
])]
class BoardAssignment extends Model
{
    /** Role yang tetap berlaku selama periodenya dalam proses pemilihan. */
    public const CONTINUING_ROLES = ['dewan_pengawas', 'moderator_pusat', 'moderator_chapter', 'divisi_mitra'];

    protected function casts(): array
    {
        return ['is_head' => 'boolean', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function memberProfile(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class);
    }

    /**
     * Penugasan yang berlaku pada tanggal itu. Satu definisi untuk izin dan daftar pengurus:
     * penugasan, periode, jabatan, unit, dan keanggotaan orangnya semuanya harus masih sah.
     */
    public function scopeEffectiveOn(Builder $query, string $today): void
    {
        $query
            ->where('board_assignments.status', 'aktif')
            ->where('board_assignments.starts_on', '<=', $today)
            ->where(fn (Builder $current) => $current
                ->whereHas('term', fn (Builder $term) => $term->where('status', 'aktif')
                    ->where('starts_on', '<=', $today)->where('ends_on', '>=', $today))
                // Keputusan 6B-3: badan ini tetap bekerja sampai pengurus baru disahkan.
                ->orWhere(fn (Builder $carried) => $carried
                    ->whereHas('position.role', fn (Builder $role) => $role->whereIn('code', self::CONTINUING_ROLES))
                    ->whereHas('term', fn (Builder $term) => $term->whereIn('status', ['aktif', 'pemilihan'])->where('starts_on', '<=', $today))
                    ->whereExists(fn (Query $q) => $q->from('elections')
                        ->whereColumn('elections.organization_id', 'board_assignments.organization_id')
                        ->where('elections.status', '!=', 'disahkan'))))
            ->whereHas('position', fn (Builder $position) => $position->where('status', 'aktif')
                ->where(fn (Builder $q) => $q->whereNull('org_unit_id')
                    ->orWhereHas('unit', fn (Builder $unit) => $unit->where('status', 'aktif'))))
            ->whereHas('memberProfile', fn (Builder $member) => $member->where('status', 'aktif'))
            // Pengurus chapter harus anggota chapter itu; pengurus regional anggota wilayahnya.
            ->whereExists(fn (Query $q) => $q->from('organizations as served')
                ->whereColumn('served.id', 'board_assignments.organization_id')
                ->where(fn (Query $area) => $area->where('served.type', 'nasional')
                    ->orWhereExists(fn (Query $m) => $m->from('org_members as m')
                        ->join('organizations as home', 'home.id', '=', 'm.organization_id')
                        ->whereColumn('m.member_profile_id', 'board_assignments.member_profile_id')
                        ->whereNull('m.left_at')
                        ->where(fn (Query $h) => $h->whereColumn('home.id', 'served.id')
                            ->orWhereColumn('home.parent_id', 'served.id')))));
    }
}
