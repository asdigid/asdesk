<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailOperation extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'hosting_account_id' => 'integer', 'requested_by' => 'integer', 'finished_at' => 'datetime'];
    }
}
