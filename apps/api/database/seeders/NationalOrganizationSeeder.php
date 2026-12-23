<?php

namespace Database\Seeders;

use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Seeder;

class NationalOrganizationSeeder extends Seeder
{
    public function run(): void
    {
        Organization::query()->firstOrCreate(
            ['type' => 'nasional'],
            ['name' => 'Nouvo Indonesia', 'status' => 'aktif'],
        );
    }
}
