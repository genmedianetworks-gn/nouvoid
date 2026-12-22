<?php

namespace App\Modules\Organization\Http;

use App\Modules\Organization\Models\Organization;

/** Satu-satunya bentuk organisasi yang keluar dari API. Daftar kolom sengaja eksplisit. */
final class OrganizationSummary
{
    public static function forPublic(Organization $organization): array
    {
        $parent = $organization->parent;

        return [
            'id' => $organization->id,
            'type' => $organization->type->value,
            'name' => $organization->name,
            'region' => $organization->region,
            'status' => $organization->publicStatus(),
            'parent' => $parent?->isPubliclyVisible()
                ? ['id' => $parent->id, 'type' => $parent->type->value, 'name' => $parent->name]
                : null,
        ];
    }

    public static function forMember(Organization $organization): array
    {
        return [
            'id' => $organization->id,
            'type' => $organization->type->value,
            'name' => $organization->name,
            'status' => $organization->publicStatus(),
        ];
    }
}
