<?php

namespace Database\Factories;

use App\Models\Reseller;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Reseller> */
class ResellerFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['name' => fake()->unique()->company(), 'contact_email' => fake()->safeEmail(), 'is_active' => true];
    }
}
