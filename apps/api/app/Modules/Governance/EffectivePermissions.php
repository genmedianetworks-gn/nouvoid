<?php

namespace App\Modules\Governance;

use App\Models\User;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\Memo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya sumber izin pengurus. Dihitung ulang tiap dipanggil dari data server,
 * sehingga pencabutan berlaku seketika. Tidak membaca apa pun kiriman client.
 */
class EffectivePermissions
{
    public function __construct(private readonly InterimRights $interim) {}

    /** Tanggal hari ini menurut WIB; batas periode mengikuti kalender ini. */
    public static function today(): string
    {
        return now('Asia/Jakarta')->toDateString();
    }

    /** @return Collection<int, array{assignment: BoardAssignment, permissions: Collection}> */
    public function grants(User $user): Collection
    {
        return app(Memo::class)->get("izin:{$user->getKey()}", fn () => $this->loadGrants($user));
    }

    private function loadGrants(User $user): Collection
    {
        $assignments = BoardAssignment::query()
            ->effectiveOn(self::today())
            ->whereHas('memberProfile', fn ($q) => $q->where('user_id', $user->id))
            ->with(['organization', 'term', 'position.unit', 'position.role'])
            ->orderBy('id')
            ->get();

        $byRole = DB::table('role_permissions')
            ->whereIn('role_id', $assignments->pluck('position.role_id')->filter())
            ->orderBy('permission')->orderBy('scope')
            ->get()->groupBy('role_id');

        return $assignments->map(function (BoardAssignment $assignment) use ($byRole) {
            $role = $assignment->position->role;
            $permissions = $role === null ? collect() : ($byRole[$role->id] ?? collect());

            // Role yang terikat fungsi unit hanya berlaku di unit berfungsi itu.
            if ($role?->unit_function !== null && $assignment->position->unit?->function !== $role->unit_function) {
                $permissions = collect();
            }

            // Organisasi yang tidak berjalan: pengurusnya hanya boleh membaca alasan status.
            // Yang ditangguhkan masih boleh membayar tagihannya, karena itu jalan untuk aktif lagi.
            if (! $this->isRunning($assignment->organization)) {
                $allowed = [Permission::ViewStatusReason->value];
                if ($assignment->organization->status === OrganizationStatus::Suspended) {
                    $allowed[] = Permission::PayOrgBills->value;
                }
                $permissions = $permissions->whereIn('permission', $allowed);
            }

            // Menunggak: fitur organisasi ditutup. Regional tetap memverifikasi pembayaran
            // chapter di wilayahnya agar chapter tidak ikut tertahan.
            if ($assignment->organization->status === OrganizationStatus::Arrears) {
                $allowed = [Permission::ViewStatusReason->value, Permission::PayOrgBills->value];
                if ($assignment->organization->type === OrganizationType::Regional) {
                    $allowed[] = Permission::VerifyPayments->value;
                }
                $permissions = $permissions->whereIn('permission', $allowed);
            }

            // Dewan pengawas, moderator, dan divisi mitra yang terus bekerja selama pemilihan.
            $carried = $assignment->term->status !== 'aktif' || $assignment->term->isExpired(self::today());

            return ['assignment' => $assignment, 'permissions' => $permissions->values(), 'carried' => $carried];
        });
    }

    /**
     * Penugasan pengurus harian. Dewan pengawas badan terpisah: ia tidak dihitung sebagai pengurus
     * untuk kas, laporan, antrean, dan hal lain yang terbuka bagi "siapa pun yang menjabat".
     */
    public function officerGrants(User $user): Collection
    {
        return $this->grants($user)
            ->reject(fn (array $grant) => $grant['carried'] || $grant['assignment']->position->isSupervisory())->values();
    }

    public function isRunning(Organization $organization): bool
    {
        return in_array($organization->status, [OrganizationStatus::Active, OrganizationStatus::Arrears], true);
    }

    public function allows(User $user, Permission $permission, Organization $target): bool
    {
        return $this->matches($user, $permission, $target, includeOwn: true)
            || $this->interim->permits($user, $permission, $target);
    }

    /** Hanya dari organisasi di atasnya: untuk hal yang tidak boleh diputuskan sendiri. */
    public function allowsFromAbove(User $user, Permission $permission, Organization $target): bool
    {
        return $this->matches($user, $permission, $target, includeOwn: false);
    }

    public function holdsAnywhere(User $user, Permission $permission): bool
    {
        return $this->grants($user)->contains(
            fn (array $grant) => $grant['permissions']->contains('permission', $permission->value)
        ) || $this->interim->grants($user)->contains(fn (array $grant) => in_array($permission->value, $grant['permissions'], true));
    }

    /**
     * Organisasi tempat user memegang izin itu untuk organisasinya sendiri.
     *
     * @return list<int>
     */
    public function ownOrganizationIds(User $user, Permission $permission): array
    {
        return $this->grants($user)
            ->filter(fn (array $grant) => $grant['permissions']->contains(
                fn ($row) => $row->permission === $permission->value && $row->scope === 'sendiri'
            ))
            ->map(fn (array $grant) => $grant['assignment']->organization_id)
            ->merge($this->interim->grants($user)
                ->filter(fn (array $grant) => in_array($permission->value, $grant['permissions'], true))
                ->map(fn (array $grant) => $grant['organization']->id))
            ->unique()->values()->all();
    }

    private function matches(User $user, Permission $permission, Organization $target, bool $includeOwn): bool
    {
        return $this->grants($user)->contains(function (array $grant) use ($permission, $target, $includeOwn) {
            $from = $grant['assignment']->organization;

            return $grant['permissions']->contains(fn ($row) => $row->permission === $permission->value && match ($row->scope) {
                'sendiri' => $includeOwn && $from->id === $target->id,
                'anak' => $target->parent_id === $from->id,
                // Nasional adalah akar, jadi semua organisasi lain adalah turunannya.
                'turunan' => $from->type === OrganizationType::National && $target->id !== $from->id,
                default => false,
            });
        });
    }
}
