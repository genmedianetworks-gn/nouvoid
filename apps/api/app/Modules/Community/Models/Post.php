<?php

namespace App\Modules\Community\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Post extends Content
{
    public const KIND = 'post';

    protected function casts(): array
    {
        return ['hidden_at' => 'datetime'];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(Reaction::class);
    }

    public function organizationId(): int
    {
        return $this->thread->category->organization_id;
    }
}
