<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SqlDatabase extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['access_users' => 'array', 'managed' => 'boolean', 'present' => 'boolean', 'bytes_used' => 'integer', 'table_count' => 'integer', 'hosting_account_id' => 'integer'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class, 'hosting_account_id');
    }
}
