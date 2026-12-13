<?php

namespace Database\Factories;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HostingAccount> */
class HostingAccountFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'contact_name' => fake()->name(),
            'contact_email' => fake()->safeEmail(),
            'username' => 'u'.fake()->unique()->numerify('########'),
            'primary_domain' => fake()->unique()->bothify('site-########.example.test'),
            'php_version' => '8.4',
            'status' => HostingAccount::STATUS_PENDING,
            'created_by' => User::factory()->administrator(),
        ];
    }
}
