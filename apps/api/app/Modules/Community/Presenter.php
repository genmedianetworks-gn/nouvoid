<?php

namespace App\Modules\Community;

use App\Models\User;
use App\Modules\Community\Models\Content;
use App\Modules\Community\Models\Listing;
use App\Modules\Community\Models\Reaction;
use App\Modules\Content\MediaStorage;
use App\Modules\Content\Models\Media;
use App\Modules\Membership\Enums\MemberStatus;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Moderation\Blocks;
use Illuminate\Support\Str;

/** Bentuk jawaban forum dan listing untuk anggota. Publik punya bentuk sendiri di PublicForumController. */
class Presenter
{
    public function __construct(private readonly ForumAccess $access, private readonly Blocks $blocks, private readonly MediaStorage $storage) {}

    /** Lencana diturunkan dari status anggota; tidak pernah dari kiriman. */
    public function author(MemberProfile $member): array
    {
        return ['member_id' => $member->id, 'name' => $member->full_name, 'verified' => $member->status === MemberStatus::Active];
    }

    public function media(Content $content): array
    {
        return $content->media->map(fn (Media $media) => $this->storage->shape($media))->all();
    }

    public function reactions(Content $content, ?MemberProfile $viewer): array
    {
        $counts = $content->reactions()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');

        return [
            'reactions' => collect(Reaction::TYPES)->mapWithKeys(fn ($type) => [$type => (int) ($counts[$type] ?? 0)])->all(),
            'my_reaction' => $viewer ? $content->reactions()->where('member_profile_id', $viewer->id)->value('type') : null,
        ];
    }

    public function listing(Listing $listing, User $user): array
    {
        $listing->loadMissing('author', 'media', 'partner');
        $own = $listing->seller_user_id === $user->id;
        $partner = $listing->partner;
        $moderator = $this->access->canModerate($user, $listing->organization_id);
        $status = $listing->effectiveStatus();
        $contactable = $listing->whatsapp !== null && $status === 'aktif' && ! $listing->isHidden()
            && ! $this->blocks->between($user->id, $listing->seller_user_id);
        $editable = $own && ! $listing->isHidden();

        return [
            'id' => $listing->id, 'category' => $listing->category, 'title' => $listing->title,
            'description' => $listing->description, 'price' => $listing->price, 'condition' => $listing->condition,
            'location' => $listing->location, 'status' => $status, 'closed_reason' => $listing->closedReason(),
            'expires_at' => $listing->expires_at->toIso8601String(), 'created_at' => $listing->created_at->toIso8601String(),
            'seller' => $listing->author ? $this->author($listing->author)
                : ['member_id' => null, 'name' => $partner->business_name, 'verified' => false],
            'partner' => $partner ? ['id' => $partner->id, 'name' => $partner->business_name, 'badge' => $partner->badge()] : null,
            'media' => $this->media($listing),
            'whatsapp' => $own ? $listing->whatsapp : null,
            'whatsapp_url' => $contactable ? 'https://wa.me/'.$listing->whatsapp : null,
            'hidden' => $listing->isHidden(),
            'hidden_reason' => $own || $moderator ? $listing->hidden_reason : null,
            'can' => [
                'edit' => $editable && $status === 'aktif',
                'sold' => $own && $status === 'aktif',
                'close' => $own && $status === 'aktif',
                'renew' => $editable && $listing->closedReason() === 'kedaluwarsa',
                'moderate' => $moderator && ! $own,
                'report' => ! $own,
            ],
        ];
    }

    /** Nama publik: nama depan dan inisial nama belakang. */
    public static function publicName(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name));

        return count($parts) > 1 ? $parts[0].' '.Str::upper(Str::substr(end($parts), 0, 1)).'.' : $parts[0];
    }
}
