<?php

namespace App\Modules\Governance\Actions;

use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Role;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use App\Support\DomainError;
use Illuminate\Support\Facades\DB;

class PositionService
{
    public function create(Organization $organization, array $data, User $actor): Position
    {
        return DB::transaction(function () use ($organization, $data, $actor) {
            $unit = isset($data['org_unit_id']) ? $this->unit($organization, $data['org_unit_id']) : null;
            $role = isset($data['role_id']) ? $this->role($organization, $data['role_id'], $unit) : null;

            if (($data['level'] === 'divisi') !== ($unit !== null)) {
                throw new DomainError('invalid_level', 'Jabatan divisi wajib punya unit; jabatan inti tidak.');
            }

            $position = Position::query()->create([
                'organization_id' => $organization->id, 'organization_type' => $organization->type->value,
                'org_unit_id' => $unit?->id, 'name' => $data['name'], 'level' => $data['level'],
                'sort_order' => $data['sort_order'] ?? 0, 'role_id' => $role?->id,
            ]);
            AuditLog::record($actor, 'position.created', $position, $organization->id);

            return $position;
        });
    }

    public function update(Position $position, array $data, User $actor): Position
    {
        return DB::transaction(function () use ($position, $data, $actor) {
            $position = Position::query()->lockForUpdate()->findOrFail($position->id);
            $before = $position->attributesToArray();

            if (array_key_exists('role_id', $data) && $data['role_id'] !== $position->role_id) {
                if ($position->is_head) {
                    throw new DomainError('head_position_reserved', 'Role jabatan ketua tidak bisa diubah.');
                }
                // Role yang sudah pernah dipegang tidak boleh diganti: riwayat akan berubah arti.
                if (BoardAssignment::query()->where('position_id', $position->id)->exists()) {
                    throw new DomainError('position_in_use', 'Jabatan sudah pernah diisi; buat jabatan baru.', 409);
                }
                if ($data['role_id'] !== null) {
                    $this->role($position->organization, $data['role_id'], $position->unit);
                }
            }
            if ($position->is_head && ($data['status'] ?? 'aktif') !== 'aktif') {
                throw new DomainError('head_position_reserved', 'Jabatan ketua tidak bisa dinonaktifkan.');
            }

            $position->update($data);
            AuditLog::record($actor, 'position.updated', $position, $position->organization_id, $before);

            return $position;
        });
    }

    /** Hanya jabatan yang belum pernah diisi; sisanya dinonaktifkan agar riwayat utuh. */
    public function delete(Position $position, User $actor): void
    {
        DB::transaction(function () use ($position, $actor) {
            $position = Position::query()->lockForUpdate()->findOrFail($position->id);
            if (BoardAssignment::query()->where('position_id', $position->id)->exists()) {
                throw new DomainError('position_in_use', 'Jabatan yang pernah diisi hanya bisa dinonaktifkan.', 409);
            }
            AuditLog::record($actor, 'position.deleted', $position, $position->organization_id, $position->attributesToArray());
            $position->delete();
        });
    }

    private function unit(Organization $organization, int $id): OrgUnit
    {
        return OrgUnit::query()->where('organization_id', $organization->id)->where('status', 'aktif')->find($id)
            ?? throw new DomainError('invalid_unit', 'Unit tidak ada di organisasi ini atau tidak aktif.');
    }

    private function role(Organization $organization, int $id, ?OrgUnit $unit): Role
    {
        $role = Role::query()->where('organization_type', $organization->type->value)->find($id)
            ?? throw new DomainError('invalid_role', 'Role tidak berlaku di tingkat organisasi ini.');

        if ($role->is_head) {
            throw new DomainError('head_position_reserved', 'Jabatan ketua dibuat lewat pengakuan ketua.');
        }
        if ($role->unit_function !== null && $unit?->function !== $role->unit_function) {
            throw new DomainError('unit_function_mismatch', 'Role ini hanya untuk unit berfungsi '.$role->unit_function.'.');
        }

        return $role;
    }
}
