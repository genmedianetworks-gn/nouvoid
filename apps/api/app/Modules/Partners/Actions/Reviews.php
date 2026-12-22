<?php

namespace App\Modules\Partners\Actions;

use App\Models\User;
use App\Modules\Community\ForumAccess;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Moderation\Blocks;
use App\Modules\Moderation\ContentFilter;
use App\Modules\Partners\Models\Partner;
use App\Modules\Partners\Models\PartnerReview;
use App\Modules\Partners\PartnerAccess;
use App\Support\DomainError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Ulasan hanya oleh anggota, satu per mitra, dan tidak pernah dihapus karena langganan. */
class Reviews
{
    public function __construct(
        private readonly ForumAccess $members,
        private readonly PartnerAccess $access,
        private readonly ContentFilter $filter,
        private readonly Blocks $blocks,
    ) {}

    public function create(User $user, Partner $partner, int $rating, string $body): PartnerReview
    {
        abort_unless($partner->status === 'lolos', 404);
        $member = $this->members->member($user);
        if ($this->access->isOwner($user, $partner)) {
            throw new DomainError('self_review', 'Tidak bisa mengulas usaha sendiri.', 403);
        }
        $this->blocks->requireInteraction($user->id, $partner->owner_user_id);
        $this->filter->check($body);

        try {
            $review = DB::transaction(fn () => PartnerReview::query()->create([
                'partner_id' => $partner->id, 'member_profile_id' => $member->id, 'rating' => $rating, 'body' => $body,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new DomainError('review_exists', 'Anda sudah mengulas mitra ini.', 409);
        }

        return $review->refresh();
    }

    public function reply(User $user, PartnerReview $review, string $reply): PartnerReview
    {
        $partner = $review->partner;
        $this->access->requireOwner($user, $partner);
        $this->access->requireNotRevoked($partner);
        if ($partner->current() === null) {
            throw new DomainError('package_feature_unavailable', 'Balasan ulasan hanya untuk mitra berlangganan aktif.', 403);
        }
        $this->filter->check($reply);
        $before = $review->attributesToArray();
        $review->update(['reply' => $reply, 'replied_at' => now()]);
        AuditLog::record($user, 'partner_review.replied', $review, null, $before);

        return $review;
    }
}
