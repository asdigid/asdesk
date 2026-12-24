<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class HostingDomain extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['hosting_account_id' => 'integer', 'created_by' => 'integer', 'ssl_requested' => 'boolean', 'certificate_expires_at' => 'datetime', 'next_attempt_at' => 'datetime'];
    }

    public static function aliasTargets(): Builder
    {
        return self::query()->whereIn('kind', ['addon', 'subdomain'])->where('status', 'active')->where('ssl_status', 'issued');
    }

    public static function aliasTarget(HostingAccount $account, string $hostname): HostingAccount|self
    {
        if ($hostname === $account->primary_domain && $account->status === 'active' && $account->ssl_status === 'issued') {
            return $account;
        }

        $target = self::aliasTargets()->where('hosting_account_id', $account->id)->where('name', $hostname)->lockForUpdate()->first();
        if ($target && ! DomainOperation::query()->where('hosting_domain_id', $target->id)->whereIn('status', ['queued', 'running'])->exists()) {
            return $target;
        }

        throw ValidationException::withMessages(['parent_domain' => 'Choose an HTTPS-ready website owned by this account with no pending changes.']);
    }

    public function scopePath(HostingAccount $account): string
    {
        $parent = $this->parent_domain ?? $account->primary_domain;
        $segment = in_array($this->kind, ['addon', 'alias'], true) || $parent !== $account->primary_domain ? $this->name : substr($this->name, 0, -strlen('.'.$parent));

        return '/home/'.$account->username.'/domains/'.$segment.'/';
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class, 'hosting_account_id');
    }
}
