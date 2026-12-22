<?php

namespace Database\Factories;

use App\Models\User;
use App\Modules\Membership\Models\MemberProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MemberProfile> */
class MemberProfileFactory extends Factory
{
    protected $model = MemberProfile::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'full_name' => fake()->name(),
            'member_number' => 'DEMO-'.fake()->unique()->numberBetween(10_000, 999_999),
            'type' => 'anggota_chapter',
            'status' => 'aktif',
            'joined_at' => '2026-01-01',
        ];
    }

    public function privater(): static
    {
        return $this->state(['type' => 'privater']);
    }
}
