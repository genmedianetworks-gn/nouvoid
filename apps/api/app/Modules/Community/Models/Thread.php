<?php

namespace App\Modules\Community\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Thread extends Content
{
    public const KIND = 'thread';

    protected function casts(): array
    {
        return ['locked_at' => 'datetime', 'hidden_at' => 'datetime', 'last_activity_at' => 'datetime'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ForumCategory::class, 'category_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(Reaction::class);
    }

    public function organizationId(): int
    {
        return $this->category->organization_id;
    }
}
