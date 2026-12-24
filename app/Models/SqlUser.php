<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SqlUser extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['connections' => 'integer', 'access_verified' => 'boolean', 'managed' => 'boolean', 'present' => 'boolean', 'grants' => 'array', 'hosting_account_id' => 'integer'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class, 'hosting_account_id');
    }
}
