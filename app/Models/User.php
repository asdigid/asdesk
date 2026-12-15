<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\PanelFeatureSettings;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'client_totp_secret', 'client_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function canAccessWorkspace(string $area): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->linux_hosting_account_id !== null) {
            return $area === 'client' && $this->clientAccounts()->exists();
        }

        if ($area === 'admin' || $this->is_admin) {
            return $area === 'admin' && (bool) $this->is_admin;
        }

        return match ($area) {
            'reseller' => PanelFeatureSettings::current()['resellers_enabled'] && Reseller::query()->accessibleBy($this)->exists(),
            'client' => $this->clientAccounts()->exists(),
            default => false,
        };
    }

    public function clientAccounts(): Builder
    {
        if ($this->linux_hosting_account_id !== null) {
            return HostingAccount::query()->whereKey($this->linux_hosting_account_id)
                ->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES);
        }

        return HostingAccount::query()->where(function (Builder $accounts): void {
            $accounts->where('login_user_id', $this->id)
                ->orWhere(function (Builder $accounts): void {
                    $accounts->whereNull('login_user_id')->whereIn('id', Reseller::query()
                        ->where('login_user_id', $this->id)->where('is_active', true)->select('hosting_account_id'));
                });
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'client_totp_secret' => 'encrypted',
            'client_recovery_codes' => 'encrypted:array',
            'client_totp_last_step' => 'integer',
        ];
    }
}
