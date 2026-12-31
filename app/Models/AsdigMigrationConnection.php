<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AsdigMigrationConnection extends Model
{
    protected $fillable = [
        'created_by',
        'display_name',
        'host',
        'port',
        'username',
        'auth_method',
        'identity',
        'fingerprint',
        'last_connected_at',
    ];

    protected function casts(): array
    {
        return [
            'last_connected_at' => 'datetime',
        ];
    }
}
