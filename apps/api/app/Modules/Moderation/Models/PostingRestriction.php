<?php

namespace App\Modules\Moderation\Models;

use Illuminate\Database\Eloquent\Model;

class PostingRestriction extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['until' => 'datetime', 'lifted_at' => 'datetime'];
    }

    public static function activeFor(int $userId): bool
    {
        return self::query()->where('user_id', $userId)->whereNull('lifted_at')->where('until', '>', now())->exists();
    }
}
