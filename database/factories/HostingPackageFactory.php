<?php

namespace Database\Factories;

use App\Models\HostingPackage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<HostingPackage> */
class HostingPackageFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'Package '.fake()->unique()->numerify('########'), 'description' => null,
            'is_active' => true, 'revision' => 1, 'disk_space_mb' => 10240, 'bandwidth_gb' => 100,
            'domains_limit' => 5, 'databases_limit' => 10, 'mailboxes_limit' => 10,
            'ftp_accounts_limit' => 1, 'process_limit' => 40, 'php_max_children' => 3,
            'request_timeout' => 120, 'open_files' => 1024, 'backup_enabled' => true,
        ];
    }
}
