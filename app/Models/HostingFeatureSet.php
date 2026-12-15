<?php

namespace App\Models;

use Database\Factories\HostingFeatureSetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'capabilities'])]
class HostingFeatureSet extends Model
{
    /** @use HasFactory<HostingFeatureSetFactory> */
    use HasFactory;

    public const CAPABILITIES = [
        'dns_view' => 'View customer DNS zones',
        'dns_edit' => 'Edit customer DNS records',
        'ssl' => 'Manage customer SSL certificates',
        'support' => 'Handle and escalate customer support tickets',
        'nameservers' => 'Manage default nameservers',
        'create' => 'Create hosting accounts',
        'php_version' => 'Choose PHP version for new hosting accounts',
        'ssh' => 'Enable SSH and SFTP for new hosting accounts',
        'backup' => 'Offer account backups',
        'contact' => 'Edit hosting account contact details',
        'credentials' => 'Reset hosting passwords',
        'suspend' => 'Suspend and reactivate accounts',
        'package' => 'Change assigned hosting packages',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['capabilities' => 'array'];
    }

    public function resellers(): HasMany
    {
        return $this->hasMany(Reseller::class);
    }

    public function allows(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }
}
