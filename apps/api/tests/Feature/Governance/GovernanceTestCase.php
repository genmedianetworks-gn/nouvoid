<?php

namespace Tests\Feature\Governance;

use App\Models\User;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Role;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

abstract class GovernanceTestCase extends TestCase
{
    use RefreshDatabase;

    protected Organization $national;

    protected Organization $west;

    protected Organization $east;

    protected Organization $chapterA;

    protected Organization $chapterB;

    protected Organization $chapterEast;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-22 10:00:00 Asia/Jakarta');
        $this->seed(RoleSeeder::class);

        $this->national = Organization::factory()->nasional()->create();
        $this->west = Organization::factory()->regional($this->national)->create();
        $this->east = Organization::factory()->regional($this->national)->create();
        $this->chapterA = Organization::factory()->chapter($this->west)->create();
        $this->chapterB = Organization::factory()->chapter($this->west)->create();
        $this->chapterEast = Organization::factory()->chapter($this->east)->create();
    }

    /** Anggota aktif; bila organisasi chapter, sekaligus tercatat di sana. */
    protected function member(?Organization $home = null): MemberProfile
    {
        $member = MemberProfile::factory()->create();
        $home ??= $this->chapterA;

        $member->memberships()->create([
            'organization_id' => $home->id, 'organization_type' => $home->type->value,
            'joined_at' => '2026-01-01', 'status' => 'aktif',
        ]);

        return $member;
    }

    protected function term(Organization $organization, array $attributes = []): Term
    {
        return Term::query()->create($attributes + [
            'organization_id' => $organization->id, 'name' => '2026-2028',
            'starts_on' => '2026-01-01', 'ends_on' => '2028-12-31', 'status' => 'aktif',
        ]);
    }

    protected function position(Organization $organization, ?string $roleCode, ?OrgUnit $unit = null, ?string $name = null): Position
    {
        $role = $roleCode ? Role::query()->where('code', $roleCode)->sole() : null;

        return Position::query()->create([
            'organization_id' => $organization->id,
            'organization_type' => $organization->type->value,
            'org_unit_id' => $unit?->id,
            'name' => $name ?? 'Jabatan '.fake()->unique()->numberBetween(1, 1_000_000),
            'level' => $unit ? 'divisi' : 'inti',
            'role_id' => $role?->id,
            'is_head' => $role?->is_head ?? false,
        ]);
    }

    protected function assign(Position $position, Term $term, MemberProfile $member, array $attributes = []): BoardAssignment
    {
        return BoardAssignment::query()->create($attributes + [
            'organization_id' => $term->organization_id, 'term_id' => $term->id,
            'position_id' => $position->id, 'is_head' => $position->is_head,
            'member_profile_id' => $member->id, 'starts_on' => $term->starts_on, 'status' => 'aktif',
        ]);
    }

    /** Pengurus aktif dengan role tertentu; mengembalikan akunnya. */
    protected function officer(Organization $organization, string $roleCode, ?OrgUnit $unit = null): User
    {
        $term = Term::query()->where('organization_id', $organization->id)->where('status', 'aktif')->first()
            ?? $this->term($organization);
        $home = match ($organization->type->value) {
            'chapter' => $organization,
            'regional' => $organization->is($this->east) ? $this->chapterEast : $this->chapterA,
            default => $this->chapterA,
        };
        $member = $this->member($home);
        $this->assign($this->position($organization, $roleCode, $unit), $term, $member);

        return $member->user;
    }

    protected function admin(): User
    {
        $user = User::factory()->create();
        SystemAdmin::query()->create(['user_id' => $user->id, 'granted_at' => now()]);

        return $user;
    }
}
