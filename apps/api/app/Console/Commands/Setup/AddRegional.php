<?php

namespace App\Console\Commands\Setup;

use App\Models\User;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Enums\OrganizationStatus;
use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use App\Support\DomainError;

class AddRegional extends SetupCommand
{
    protected $signature = 'ops:add-regional {name} {--region= : Wilayah} {--by= : Email admin sistem}';

    protected $description = 'Menambah pengurus regional';

    protected function apply(User $actor): string
    {
        $national = Organization::national();
        $name = $this->required((string) $this->argument('name'), 'Nama', 150);
        if (Organization::query()->where('parent_id', $national->id)->where('name', $name)->exists()) {
            throw new DomainError('regional_exists', 'Regional dengan nama itu sudah ada.');
        }
        $regional = Organization::query()->create([
            'type' => OrganizationType::Regional, 'parent_id' => $national->id, 'name' => $name,
            'region' => $this->required((string) $this->option('region'), 'Wilayah', 100), 'status' => OrganizationStatus::Active,
        ]);
        AuditLog::record($actor, 'organization.created', $regional, $regional->id);

        return "Regional dibuat dengan id {$regional->id}.";
    }
}
