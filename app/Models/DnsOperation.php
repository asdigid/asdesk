<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DnsOperation extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'dns_zone_id' => 'integer', 'requested_by' => 'integer', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
