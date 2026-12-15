<?php

namespace App\Models;

use App\PanelFeatureSettings;
use Database\Factories\ResellerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Fillable(['name', 'contact_email', 'is_active', 'hosting_feature_set_id', 'account_limit', 'disk_quota_mb', 'bandwidth_limit_gb', 'overselling_override'])]
class Reseller extends Model
{
    public const PRIVILEGES = [
        'dns_view' => 'View customer DNS zones',
        'dns_edit' => 'Edit customer DNS records',
        'ssl' => 'Manage customer SSL certificates',
        'support' => 'Handle and escalate customer support tickets',
        'dedicated_ip' => 'Assign dedicated hosting IPv4 addresses',
        'nameservers' => 'Manage default nameservers',
        'create' => 'Create hosting accounts',
        'php_version' => 'Choose PHP version for new hosting accounts',
        'ssh' => 'Enable SSH and SFTP for new hosting accounts',
        'backup' => 'Offer account backups',
        'package' => 'Assign approved hosting packages',
        'contact' => 'Edit hosting account contact details',
        'credentials' => 'Reset hosting passwords',
        'suspend' => 'Suspend and reactivate accounts',
    ];

    public static function linkableLogin(string $email): ?User
    {
        $user = User::query()->where('email', strtolower($email))->whereNull('linux_hosting_account_id')
            ->lockForUpdate()->first();

        if ($user === null || $user->is_admin || ! $user->is_active) {
            return null;
        }

        $alreadyLinked = self::query()->where('login_user_id', $user->id)
            ->orWhere(fn (Builder $query) => $query->whereNull('login_user_id')->whereHas(
                'hostingAccount', fn (Builder $account) => $account->where('login_user_id', $user->id),
            ))->exists();

        return $alreadyLinked ? null : $user;
    }

    public static function forLogin(User $user, bool $lock = false): self
    {
        abort_if($user->is_admin || ! $user->is_active, 403);
        $query = self::query()->accessibleBy($user)->orderByRaw('CASE WHEN login_user_id IS NULL THEN 1 ELSE 0 END')->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        $reseller = $query->first() ?? abort(403);
        if ($lock) {
            $reseller->setRelation('featureSet', $reseller->featureSet()->sharedLock()->first());
        }

        return $reseller;
    }

    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $query->where('is_active', true)->where('login_enabled', true)
            ->where(function (Builder $query) use ($user): void {
                $query->where('login_user_id', $user->id)
                    ->orWhere(function (Builder $query) use ($user): void {
                        $query->whereNull('login_user_id')->whereHas('hostingAccount', function (Builder $account) use ($user): void {
                            $account->where('login_user_id', $user->id);
                        });
                    });
            });
    }

    public function featureSet(): BelongsTo
    {
        return $this->belongsTo(HostingFeatureSet::class, 'hosting_feature_set_id');
    }

    public function allows(string $privilege): bool
    {
        $globalSetting = PanelFeatureSettings::RESELLER_PROVISIONING[$privilege] ?? null;
        $granted = $this->featureSet?->allows($privilege) ?? in_array($privilege, $this->privileges ?? [], true);

        return $granted || ($globalSetting !== null && PanelFeatureSettings::current()[$globalSetting]);
    }

    public function canManageHostingPackages(): bool
    {
        return $this->allows('package') || PanelFeatureSettings::current()['reseller_package_management_enabled'];
    }

    public function allowsOverselling(): bool
    {
        return $this->overselling_override ?? PanelFeatureSettings::resellerOversellingEnabled();
    }

    public function record(?int $actor, string $event): void
    {
        DB::table('reseller_activity')->insert([
            'reseller_id' => $this->id, 'actor_id' => $actor, 'event' => $event, 'created_at' => now(),
        ]);
    }

    /** @use HasFactory<ResellerFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'privileges' => 'array',
            'package_limits' => 'array',
            'archived_at' => 'datetime',
            'usage_admission_guard' => 'boolean',
            'overselling_override' => 'boolean',
            'approved_packages' => 'array',
            'dedicated_ip' => 'Assign dedicated hosting IPv4 addresses',
            'nameservers' => 'array',
            'is_active' => 'boolean',
            'account_limit' => 'integer',
            'disk_quota_mb' => 'integer',
            'bandwidth_limit_gb' => 'integer',
        ];
    }

    // Call while holding this reseller's row lock in a transaction.
    public function ensureAccountCapacity(int $limit, int $additional = 1): void
    {
        if ($limit === 0) {
            return;
        }

        if ($this->reservedAccountCount(true) + $additional > $limit) {
            throw ValidationException::withMessages([
                ($additional ? 'reseller_id' : 'account_limit') => $additional
                    ? 'The selected reseller has reached its account limit, including queued assignments.'
                    : 'The limit is below the number of assigned and queued accounts.',
            ]);
        }
    }

    public function reservedAccountCount(bool $lock = false): int
    {
        return $this->reservedAccountIds($lock)->count();
    }

    public function reservedAccountIds(bool $lock = false): Collection
    {
        $assigned = $this->accounts()->when($lock, fn ($query) => $query->sharedLock())->pluck('id');
        $pending = AccountOperation::query()->where('action', 'edit')->whereIn('status', ['queued', 'running'])
            ->where('payload->changes->reseller_id', $this->id)
            ->when($lock, fn ($query) => $query->sharedLock())->pluck('hosting_account_id');

        return $assigned->merge($pending)->unique();
    }

    public function resellerPackage(): BelongsTo
    {
        return $this->belongsTo(ResellerPackage::class);
    }

    public function hostingAccount(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(HostingAccount::class);
    }
}
