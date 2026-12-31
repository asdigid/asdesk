<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AsdigMigrationRun extends Model
{
    protected $fillable = [
        'created_by',
        'asdig_migration_connection_id',
        'job_token',
        'source_host',
        'source_port',
        'source_username',
        'auth_method',
        'fingerprint',
        'selected_accounts',
        'package_mappings',
        'state',
        'phase',
        'message',
        'latest_status',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'selected_accounts' => 'array',
            'package_mappings' => 'array',
            'latest_status' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
