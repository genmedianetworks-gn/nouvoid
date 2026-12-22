<?php

namespace App\Modules\Moderation;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Moderation\Models\ContentReport;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Antrean laporan. Laporan chapter ditangani moderator chapter itu; sisanya, termasuk chapter tanpa
 * moderator yang bisa bertindak dan laporan atas moderator itu sendiri, masuk antrean nasional.
 */
class ModerationAccess
{
    public function __construct(private readonly EffectivePermissions $permissions, private readonly ForumAccess $forum) {}

    public function isNational(User $user): bool
    {
        return $this->forum->canModerate($user, Organization::national());
    }

    /** @param  'mine'|'all'  $queue */
    public function reports(User $user, string $queue = 'mine'): Builder
    {
        $national = $this->isNational($user);
        $own = $this->permissions->ownOrganizationIds($user, Permission::ModerateContent);
        abort_unless($national || $own !== [], 403);

        // Tidak seorang pun memutus laporan atas kontennya sendiri.
        $query = ContentReport::query()->where('target_user_id', '!=', $user->id);

        if (! $national) {
            return $query->whereIn('organization_id', $own);
        }
        if ($queue === 'all') {
            return $query;
        }

        $nationalId = Organization::national()->id;
        $moderators = ContentReport::query()->distinct()->where('organization_id', '!=', $nationalId)->pluck('organization_id')
            ->mapWithKeys(fn (int $id) => [$id => $this->moderatorsOf($id)])->filter();

        return $query->where(function (Builder $q) use ($moderators) {
            $q->whereNotIn('organization_id', $moderators->keys()->all());
            foreach ($moderators as $organizationId => $users) {
                if (count($users) === 1) {
                    $q->orWhere(fn ($only) => $only->where('organization_id', $organizationId)->where('target_user_id', $users[0]));
                }
            }
        });
    }

    /** @return list<int> akun yang hari ini bisa memoderasi organisasi itu dari penugasannya sendiri */
    public function moderatorsOf(int $organizationId): array
    {
        // Organisasi menunggak, ditangguhkan, atau nonaktif kehilangan izin moderasinya.
        if (Organization::query()->find($organizationId)?->status !== OrganizationStatus::Active) {
            return [];
        }
        $roles = DB::table('role_permissions')->where('permission', Permission::ModerateContent->value)->pluck('role_id');

        return BoardAssignment::query()->effectiveOn(EffectivePermissions::today())
            ->where('organization_id', $organizationId)
            ->whereHas('position', fn ($q) => $q->whereIn('role_id', $roles))
            ->with('memberProfile')->get()
            ->pluck('memberProfile.user_id')->unique()->values()->all();
    }
}
