<?php

namespace App\Modules\Community\Models;

use App\Modules\Content\Models\Media;
use App\Modules\Membership\Models\MemberProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Induk thread, post, dan listing. Diisi hanya oleh server, tidak pernah langsung dari kiriman. */
abstract class Content extends Model
{
    /** Jenis target pada reaksi, laporan, pelanggaran, dan media. */
    public const KIND = '';

    protected $guarded = [];

    public function isHidden(): bool
    {
        return $this->hidden_at !== null;
    }

    public function authorColumn(): string
    {
        return 'author_member_id';
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(MemberProfile::class, $this->authorColumn());
    }

    public function authorUserId(): int
    {
        return $this->author->user_id;
    }

    /** Organisasi yang moderatornya menangani konten ini. */
    abstract public function organizationId(): int;

    public function media(): HasMany
    {
        return $this->hasMany(Media::class, 'owner_id')->where('owner_type', static::KIND)->orderBy('sort_order');
    }
}
