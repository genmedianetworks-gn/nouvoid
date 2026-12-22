<?php

namespace App\Modules\Organization\Models;

use App\Modules\Membership\Models\OrgMember;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Enums\OrganizationType;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['type', 'parent_id', 'name', 'region', 'status', 'status_reason', 'status_source', 'legal_number'])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    public const PUBLIC_STATUSES = [OrganizationStatus::Active, OrganizationStatus::Arrears];

    protected static function newFactory(): OrganizationFactory
    {
        return OrganizationFactory::new();
    }

    protected function casts(): array
    {
        return ['type' => OrganizationType::class, 'status' => OrganizationStatus::class];
    }

    public static function national(): self
    {
        return self::query()->where('type', OrganizationType::National)->firstOrFail();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(OrgMember::class);
    }

    public function scopePubliclyVisible(Builder $query): void
    {
        $query->whereIn('status', self::PUBLIC_STATUSES);
    }

    public function isPubliclyVisible(): bool
    {
        return in_array($this->status, self::PUBLIC_STATUSES, true);
    }

    /** Tunggakan adalah urusan internal: ke luar terbaca aktif. */
    public function publicStatus(): string
    {
        return $this->status === OrganizationStatus::Arrears ? OrganizationStatus::Active->value : $this->status->value;
    }
}
