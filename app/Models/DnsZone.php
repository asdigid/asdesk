<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DnsZone extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['records' => 'array', 'editable' => 'boolean', 'checked_at' => 'datetime'];
    }
}
