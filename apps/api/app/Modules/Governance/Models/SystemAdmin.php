<?php

namespace App\Modules\Governance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'granted_at', 'revoked_at'])]
class SystemAdmin extends Model
{
    protected function casts(): array
    {
        return ['granted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public static function isActive(User $user): bool
    {
        return self::query()->where('user_id', $user->id)->whereNull('revoked_at')->exists();
    }
}
