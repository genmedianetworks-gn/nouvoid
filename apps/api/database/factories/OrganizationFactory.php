<?php

namespace Database\Factories;

use App\Modules\Organization\Enums\OrganizationType;
use App\Modules\Organization\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Organization> */
class OrganizationFactory extends Factory
{
    protected $model = Organization::class;

    public function definition(): array
    {
        return [
            'type' => 'chapter',
            'name' => 'Organisasi Contoh '.fake()->unique()->numberBetween(1, 1_000_000),
            'region' => 'Wilayah Contoh',
            'status' => 'aktif',
        ];
    }

    public function nasional(): static
    {
        return $this->state(['type' => 'nasional', 'parent_id' => null]);
    }

    public function regional(?Organization $national = null): static
    {
        return $this->state(fn () => [
            'type' => 'regional',
            'parent_id' => ($national
                ?? Organization::query()->where('type', OrganizationType::National)->first()
                ?? Organization::factory()->nasional()->create())->id,
        ]);
    }

    public function chapter(?Organization $regional = null): static
    {
        return $this->state(fn () => [
            'type' => 'chapter',
            'parent_id' => ($regional ?? Organization::factory()->regional()->create())->id,
        ]);
    }
}
