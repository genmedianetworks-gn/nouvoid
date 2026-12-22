<?php

namespace Database\Factories;

use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\Motorcycle;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Motorcycle> */
class MotorcycleFactory extends Factory
{
    protected $model = Motorcycle::class;

    public function definition(): array
    {
        return [
            'member_profile_id' => MemberProfile::factory(),
            'variant' => 'Nouvo Z',
            'year' => 2010,
            'color' => 'Biru',
        ];
    }
}
