<?php

namespace App\Modules\Moderation\Actions;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Community\Models\Content;
use App\Modules\Community\Models\Listing;
use App\Modules\Community\Models\Post;
use App\Modules\Community\Models\Thread;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Moderation\Models\ContentReport;
use App\Modules\Organization\Models\Organization;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerReview;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Organisasi penerima laporan diturunkan dari objeknya. Hanya yang bisa dilihat yang bisa dilaporkan. */
class SubmitReport
{
    public function __construct(private readonly ForumAccess $access) {}

    public function handle(User $user, array $data): ContentReport
    {
        [$targetUser, $organizationId, $snapshot] = $this->inspect($user, $data['target_type'], $data['target_id']);
        if ($targetUser === $user->id) {
            throw new DomainError('self_report', 'Anda tidak bisa melaporkan milik sendiri.');
        }

        return DB::transaction(function () use ($user, $data, $targetUser, $organizationId, $snapshot) {
            User::query()->lockForUpdate()->findOrFail($user->id);
            if (ContentReport::query()->where('reporter_user_id', $user->id)->where('target_type', $data['target_type'])
                ->where('target_id', $data['target_id'])->whereIn('status', ContentReport::OPEN)->exists()) {
                throw new DomainError('report_exists', 'Anda sudah melaporkan ini dan sedang ditangani.', 409);
            }

            return ContentReport::query()->create([
                'reporter_user_id' => $user->id, 'target_type' => $data['target_type'], 'target_id' => $data['target_id'],
                'target_user_id' => $targetUser, 'organization_id' => $organizationId, 'reason' => $data['reason'],
                'note' => $data['note'] ?? null, 'target_snapshot' => $snapshot,
            ]);
        });
    }

    /** @return array{int, int, array} akun pemilik, organisasi penanggung jawab, salinan isi */
    private function inspect(User $user, string $type, int $id): array
    {
        if ($type === 'user') {
            $this->access->member($user);
            $member = MemberProfile::query()->findOrFail($id);

            return [$member->user_id, $this->access->chapterOf($member) ?? Organization::national()->id,
                ['author_name' => $member->full_name]];
        }

        // Laporan mitra dan ulasan ditangani pusat.
        if ($type === 'partner' || $type === 'ulasan') {
            $model = $type === 'partner'
                ? Partner::query()->where('status', 'lolos')->findOrFail($id)
                : PartnerReview::query()->where('status', 'terbit')->findOrFail($id);

            return $type === 'partner'
                ? [$model->owner_user_id, Organization::national()->id, ['title' => $model->business_name, 'body' => $model->address]]
                : [$model->member->user_id, Organization::national()->id, ['body' => $model->body, 'rating' => $model->rating, 'author_name' => $model->member->full_name]];
        }

        $target = match ($type) {
            'thread' => Thread::query()->findOrFail($id),
            'post' => Post::query()->findOrFail($id),
            'listing' => Listing::query()->findOrFail($id),
        };
        $this->requireVisible($user, $target);

        return [$target->authorUserId(), $target->organizationId(), [
            'title' => $target->title, 'body' => $target->body ?? $target->description, 'price' => $target->price,
            'author_name' => $target->author?->full_name ?? $target->partner->business_name, 'media_ids' => $type === 'post' ? [] : $target->media->pluck('id')->all(),
        ]];
    }

    private function requireVisible(User $user, Content $target): void
    {
        if ($target->isHidden()) {
            throw new NotFoundHttpException;
        }

        if ($target instanceof Listing) {
            $this->access->member($user);
            if ($target->effectiveStatus() === 'ditutup') {
                throw new NotFoundHttpException;
            }

            return;
        }

        $thread = $target instanceof Post ? $target->thread : $target;
        // Konten publik boleh dilaporkan akun mana pun yang sudah masuk.
        if ($thread->category->visibility === 'publik' && ! $thread->isHidden()) {
            return;
        }
        $this->access->requireThread($user, $thread);
    }
}
