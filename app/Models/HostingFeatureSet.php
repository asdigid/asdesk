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
        'create' => 'Create hosting accounts',
        'backup' => 'Offer account backups',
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
