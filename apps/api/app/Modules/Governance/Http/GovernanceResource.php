<?php

namespace App\Modules\Governance\Http;

use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Term;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;

/** Bentuk keluaran API kepengurusan. Daftar kolom sengaja eksplisit: tanpa email, telepon, nomor anggota. */
final class GovernanceResource
{
    public static function organization(Organization $organization): array
    {
        return ['id' => $organization->id, 'type' => $organization->type->value, 'name' => $organization->name];
    }

    public static function term(Term $term): array
    {
        return [
            'id' => $term->id, 'name' => $term->name, 'starts_on' => $term->starts_on->toDateString(),
            'ends_on' => $term->ends_on->toDateString(), 'status' => $term->status,
        ];
    }

    public static function unit(OrgUnit $unit): array
    {
        return ['id' => $unit->id, 'name' => $unit->name, 'function' => $unit->function, 'status' => $unit->status];
    }

    public static function position(Position $position): array
    {
        return [
            'id' => $position->id, 'name' => $position->name, 'level' => $position->level,
            'org_unit_id' => $position->org_unit_id, 'role_id' => $position->role_id, 'is_head' => $position->is_head,
            'sort_order' => $position->sort_order, 'status' => $position->status,
        ];
    }

    public static function assignment(BoardAssignment $assignment): array
    {
        return [
            'id' => $assignment->id,
            'position' => $assignment->position->name,
            'unit' => $assignment->position->unit?->name,
            'level' => $assignment->position->level,
            'member_name' => $assignment->memberProfile->full_name,
            'supervisory' => $assignment->position->isSupervisory(),
            'replaces_assignment_id' => $assignment->replaces_assignment_id,
            'starts_on' => $assignment->starts_on->toDateString(),
            'ends_on' => $assignment->ends_on?->toDateString(),
        ];
    }
}
