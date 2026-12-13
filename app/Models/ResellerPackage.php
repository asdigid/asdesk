<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ResellerPackage extends Model
{
    public const LIMITS = [
        'account_limit' => ['Hosting accounts', 1000000],
        'disk_quota_mb' => ['Disk quota (MiB)', 2147483647],
        'bandwidth_limit_gb' => ['Monthly bandwidth (GiB)', 2147483647],
    ];

    protected $table = 'reseller_presets';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function limits(): array
    {
        return array_intersect_key($this->settings, self::LIMITS);
    }
}
