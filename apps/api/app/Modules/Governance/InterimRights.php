<?php

namespace App\Modules\Governance;

use App\Models\User;
use App\Modules\Governance\Elections\Models\CommitteeMember;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\Handover;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\Memo;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pengurusan sementara selama pemilihan. Tiga sumber: ketua dan bendahara panitia sesudah sertijab;
 * ketua panitia munas untuk regional yang periodenya habis; pengurus lama yang periodenya habis
 * sebelum sertijab. Semuanya memakai daftar terbatas yang sama.
 */
class InterimRights
{
    /** Izin role yang boleh dipakai pengurus sementara, selalu hanya untuk organisasi itu sendiri. */
    public const PERMISSIONS = [Permission::VerifyPayments, Permission::PayOrgBills, Permission::ViewStatusReason];

    /** @var array<string, list<string>> hal terbatas dan izin asal yang membuat pengurus lama memilikinya */
    public const ABILITIES = [
        'view_book' => ['cash.record'],
        'pay_approved_expense' => ['cash.record'],
        'ship_paid_order' => ['merchandise.sell'],
        'record_event_refund' => ['cash.record'],
        'upload_sponsor_proof' => ['cash.record'],
    ];

    /** @return Collection<int, array{organization: Organization, permissions: list<string>, abilities: list<string>, basis: string}> */
    public function grants(User $user): Collection
    {
        return app(Memo::class)->get("izin-sementara:{$user->getKey()}", fn () => $this->loadGrants($user));
    }

    private function loadGrants(User $user): Collection
    {
        $member = $user->memberProfile()->first();
        if ($member?->status !== MemberStatus::Active) {
            return collect();
        }
        $today = EffectivePermissions::today();
        $grants = collect();
        $all = array_map(fn (Permission $p) => $p->value, self::PERMISSIONS);

        $seats = CommitteeMember::query()->where('member_profile_id', $member->id)->whereIn('role', ['ketua', 'bendahara'])->get();
        foreach ($seats as $seat) {
            $election = Election::query()->with('organization')->find($seat->election_id);
            if ($election === null || $election->status === 'disahkan') {
                continue;
            }
            if ($this->handedOver($election->id)) {
                $grants->push($this->grant($election->organization, $all, array_keys(self::ABILITIES), 'panitia'));
            }
            // Keputusan 6B-15: regional yang periodenya habis sementara munas berjalan.
            if ($election->forum === 'munas' && $seat->role === 'ketua') {
                foreach ($this->uncoveredRegions($today) as $region) {
                    $grants->push($this->grant($region, $all, array_keys(self::ABILITIES), 'ketua_munas'));
                }
            }
        }

        return $grants->merge($this->expiredBoard($member->id, $today))->values();
    }

    public function permits(User $user, Permission $permission, Organization $target): bool
    {
        return $this->grants($user)->contains(
            fn (array $g) => $g['organization']->id === $target->id && in_array($permission->value, $g['permissions'], true)
        );
    }

    public function can(User $user, Ability $ability, Organization $target): bool
    {
        // Kas dan penjualan organisasi yang menunggak tetap tertutup, sama seperti pengurus biasa.
        return $target->status === OrganizationStatus::Active && $this->grants($user)->contains(
            fn (array $g) => $g['organization']->id === $target->id && in_array($ability->value, $g['abilities'], true)
        );
    }

    /** Saat pengurus lama berhenti bekerja penuh: sertijab ke panitia atau akhir periodenya, mana yang lebih dulu. */
    public function since(Organization $organization): ?CarbonInterface
    {
        $moments = collect();
        $election = Election::query()->where('organization_id', $organization->id)->whereNull('root_election_id')
            ->where('status', '!=', 'disahkan')->first();
        $handover = $election ? Handover::query()->where('election_id', $election->id)->where('type', 'ke_panitia')->first() : null;
        if ($handover) {
            $moments->push($handover->created_at);
        }
        $term = $this->runningTerm($organization->id);
        if ($term?->isExpired(EffectivePermissions::today())) {
            $moments->push(Carbon::parse($term->ends_on->toDateString(), 'Asia/Jakarta')->endOfDay());
        }

        return $moments->sort()->first();
    }

    private function grant(Organization $organization, array $permissions, array $abilities, string $basis): array
    {
        // Batas karena status organisasi tetap berlaku.
        if (in_array($organization->status, [OrganizationStatus::Suspended, OrganizationStatus::Inactive], true)) {
            $permissions = array_values(array_intersect($permissions, $organization->status === OrganizationStatus::Suspended
                ? [Permission::ViewStatusReason->value, Permission::PayOrgBills->value] : [Permission::ViewStatusReason->value]));
            $abilities = [];
        }

        return ['organization' => $organization, 'permissions' => $permissions, 'abilities' => $abilities, 'basis' => $basis];
    }

    public function handedOver(int $rootElectionId): bool
    {
        return Handover::query()->where('election_id', $rootElectionId)->where('type', 'ke_panitia')->exists();
    }

    private function openElection(int $organizationId): ?Election
    {
        return Election::query()->where('organization_id', $organizationId)->whereNull('root_election_id')
            ->where('status', '!=', 'disahkan')->first();
    }

    private function runningTerm(int $organizationId): ?Term
    {
        return Term::query()->where('organization_id', $organizationId)->whereIn('status', ['aktif', 'pemilihan'])->first();
    }

    /** Regional yang periodenya habis dan belum diserahkan ke panitia musdanya. */
    private function uncoveredRegions(string $today): Collection
    {
        return Organization::query()->where('type', OrganizationType::Regional)
            ->whereIn('id', Term::query()->whereIn('status', ['aktif', 'pemilihan'])->where('ends_on', '<', $today)->select('organization_id'))
            ->get()->filter(function (Organization $region) {
                $election = $this->openElection($region->id);

                return $election === null || ! $this->handedOver($election->id);
            });
    }

    /** Keputusan 6B-19: pengurus lama yang periodenya habis sebelum sertijab, dengan izin asal yang dipersempit. */
    private function expiredBoard(int $memberId, string $today): Collection
    {
        $assignments = BoardAssignment::query()->where('member_profile_id', $memberId)->where('status', 'aktif')
            ->whereHas('term', fn ($q) => $q->where('status', 'aktif')->where('ends_on', '<', $today))
            ->with(['organization', 'position'])->get();
        $munas = Election::query()->where('forum', 'munas')->whereNull('root_election_id')->where('status', '!=', 'disahkan')->exists();

        return $assignments->map(function (BoardAssignment $assignment) use ($munas) {
            $organization = $assignment->organization;
            $election = $this->openElection($organization->id);
            $covered = $organization->type === OrganizationType::Regional && $munas;
            if ($election === null || $this->handedOver($election->id) || $covered) {
                return null;
            }
            $held = DB::table('role_permissions')->where('role_id', $assignment->position->role_id)->pluck('permission')->unique();
            $permissions = $held->intersect(array_map(fn (Permission $p) => $p->value, self::PERMISSIONS))->values()->all();
            $abilities = collect(self::ABILITIES)->filter(fn (array $needs) => $held->intersect($needs)->isNotEmpty())->keys();
            if ($assignment->position->level === 'inti') {
                $abilities = $abilities->push(Ability::ViewBook->value)->unique();
            }

            return $this->grant($organization, $permissions, $abilities->values()->all(), 'pengurus_lama');
        })->filter()->values();
    }
}
