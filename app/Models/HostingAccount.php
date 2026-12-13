<?php

namespace App\Models;

use Database\Factories\HostingAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable(['contact_name', 'contact_email', 'username', 'primary_domain', 'php_version'])]
class HostingAccount extends Model
{
    public const CLIENT_LOGIN_STATUSES = ['active', 'ssl_pending'];

    /** @use HasFactory<HostingAccountFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $hidden = ['pending_password_hash'];

    public const STATUS_PENDING = 'pending';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['php_ini' => 'array', 'password_changed_at' => 'datetime', 'ssh_enabled' => 'boolean', 'reseller_id' => 'integer', 'ssl_requested' => 'boolean', 'provisioned_at' => 'datetime', 'package_snapshot' => 'array', 'hosting_package_id' => 'integer', 'php_max_children' => 'integer', 'request_timeout' => 'integer', 'open_files' => 'integer'];
    }

    public function clientBackupEnabled(): bool
    {
        return (bool)data_get($this->package_snapshot,'backup_enabled',true)
            && (bool)data_get($this->package_snapshot,'reseller_backup_enabled',true)
            && (!$this->reseller_id || ($this->reseller?->is_active && $this->reseller->allows('backup')));
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'Pending provisioning',
            'provisioning' => 'Provisioning',
            'active' => 'Active',
            'suspended' => 'Suspended',
            'ssl_pending' => 'SSL pending',
            'failed' => 'Provisioning failed',
            default => 'Unknown status',
        };
    }

    public function sslLabel(): string
    {
        if (! $this->ssl_requested) {
            return 'Not requested';
        }

        return $this->ssl_status === 'issued' ? 'Certificate issued' : 'Requested — pending issuance';
    }

    public static function linuxPasswordHash(#[\SensitiveParameter] string $password): string
    {
        if (! defined('CRYPT_SHA512') || CRYPT_SHA512 !== 1) {
            throw ValidationException::withMessages(['password' => 'Linux password hashing is unavailable on this server.']);
        }
        $salt = substr(strtr(base64_encode(random_bytes(12)), '+', '.'), 0, 16);
        $hash = crypt($password, '$6$rounds=100000$'.$salt.'$');
        if (! preg_match('/\A\$6\$rounds=100000\$[A-Za-z0-9.\/]{16}\$[A-Za-z0-9.\/]{86}\z/', $hash)) {
            throw ValidationException::withMessages(['password' => 'Unable to prepare the Linux password. Try again.']);
        }

        return $hash;
    }

    public function loginUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'login_user_id');
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
