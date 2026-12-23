<?php

namespace App\Modules\Community;

use App\Models\User;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Community\Models\Thread;
use App\Modules\Finance\Dues\Standing;
use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use App\Modules\Governance\Enums\Permission;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Moderation\Models\PostingRestriction;
use App\Modules\Moderation\Models\RuleAcceptance;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;
use App\Support\Memo;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Matriks visibilitas forum dan syarat anggota. Hanya di sini. */
class ForumAccess
{
    public function __construct(private readonly EffectivePermissions $permissions, private readonly Standing $standing) {}

    /** Anggota sah untuk membaca: aktif, atau dikunci karena iuran. */
    public function findMember(User $user): ?MemberProfile
    {
        $member = $user->memberProfile()->first();
        $valid = $member !== null
            && ($member->status === MemberStatus::Active
                || ($member->status === MemberStatus::Suspended && $member->status_source === 'iuran'))
            && $member->activeMembership()->exists();

        return $valid ? $member : null;
    }

    public function member(User $user): MemberProfile
    {
        return $this->findMember($user)
            ?? throw new DomainError('membership_required', 'Hanya untuk anggota yang sah.', 403);
    }

    /** Anggota yang boleh membuat atau mengubah konten. */
    public function writer(User $user): MemberProfile
    {
        $member = $this->member($user);

        if ($this->standing->isLocked($member)) {
            throw new DomainError('membership_suspended', 'Fitur anggota terkunci karena iuran melewati tenggat.', 403);
        }
        if (PostingRestriction::activeFor($user->id)) {
            throw new DomainError('posting_restricted', 'Anda sedang dilarang membuat konten.', 403);
        }
        if (! RuleAcceptance::query()->where('user_id', $user->id)->where('version', RuleSetting::string('community.rules_version'))->exists()) {
            throw new DomainError('rules_not_accepted', 'Setujui aturan komunitas dulu.', 403);
        }

        return $member;
    }

    public function canModerate(User $user, int|Organization $organization): bool
    {
        $organization = is_int($organization)
            ? app(Memo::class)->get("organisasi:{$organization}", fn () => Organization::query()->findOrFail($organization))
            : $organization;

        return $this->permissions->allows($user, Permission::ModerateContent, $organization);
    }

    public function canRead(User $user, ForumCategory $category): bool
    {
        $member = $this->findMember($user);
        if ($member === null) {
            return false;
        }

        return $category->visibility !== 'chapter'
            || $this->chapterOf($member) === $category->organization_id
            || $this->canModerate($user, $category->organization);
    }

    /** Kategori nasional: semua anggota. Kategori chapter: hanya anggotanya. */
    public function canPost(MemberProfile $member, ForumCategory $category): bool
    {
        return $category->status === 'aktif'
            && ($category->organization->type === OrganizationType::National || $this->chapterOf($member) === $category->organization_id);
    }

    public function readableCategories(User $user): Builder
    {
        $member = $this->member($user);
        $all = ForumCategory::query()->with('organization');
        $moderated = $all->clone()->where('visibility', 'chapter')->get()
            ->filter(fn (ForumCategory $c) => $this->canModerate($user, $c->organization))->pluck('id');

        return $all->where(fn (Builder $q) => $q->where('visibility', '!=', 'chapter')
            ->orWhere('organization_id', $this->chapterOf($member))
            ->orWhereIn('id', $moderated));
    }

    public function requireRead(User $user, ForumCategory $category): void
    {
        $this->member($user);
        if (! $this->canRead($user, $category)) {
            throw new NotFoundHttpException;
        }
    }

    /** Thread tersembunyi hanya untuk penulis dan moderator. */
    public function requireThread(User $user, Thread $thread): void
    {
        $this->requireRead($user, $thread->category);

        if ($thread->isHidden() && $thread->author->user_id !== $user->id && ! $this->canModerate($user, $thread->category->organization)) {
            throw new NotFoundHttpException;
        }
    }

    public function chapterOf(MemberProfile $member): ?int
    {
        return $member->activeMembership()->value('organization_id');
    }
}
