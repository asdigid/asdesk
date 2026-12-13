<?php

namespace App\Models;

use Database\Factories\HostingPackageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'description', 'is_active', 'hosting_feature_set_id', 'disk_space_mb', 'bandwidth_gb', 'domains_limit', 'databases_limit', 'mailboxes_limit', 'ftp_accounts_limit', 'process_limit', 'php_max_children', 'request_timeout', 'open_files', 'backup_enabled'])]
class HostingPackage extends Model
{
    /** @use HasFactory<HostingPackageFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean', 'backup_enabled' => 'boolean',
            'revision' => 'integer', 'disk_space_mb' => 'integer', 'bandwidth_gb' => 'integer',
            'domains_limit' => 'integer', 'databases_limit' => 'integer', 'mailboxes_limit' => 'integer',
            'ftp_accounts_limit' => 'integer', 'process_limit' => 'integer', 'php_max_children' => 'integer',
            'request_timeout' => 'integer', 'open_files' => 'integer',
        ];
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(HostingAccount::class, 'hosting_package_id');
    }

    /** @return array<string, mixed> */
    public function accountSnapshot(): array
    {
        return array_merge($this->only([
            'name', 'revision', 'disk_space_mb', 'bandwidth_gb', 'domains_limit', 'databases_limit',
            'mailboxes_limit', 'ftp_accounts_limit', 'process_limit', 'php_max_children', 'request_timeout',
            'open_files', 'backup_enabled',
        ]), ['package_id' => $this->id, 'captured_at' => now()->utc()->toIso8601String()]);
    }
}
