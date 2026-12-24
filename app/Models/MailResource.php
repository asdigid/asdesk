<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MailResource extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['managed' => 'boolean', 'present' => 'boolean', 'hosting_account_id' => 'integer', 'quota_bytes' => 'integer', 'details' => 'array'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class, 'hosting_account_id');
    }
}
