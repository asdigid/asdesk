<?php

namespace App;

use App\Console\ScheduledBackups;
use App\Contracts\HostingAccountCreationProvider;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HostingAccountProvisioner
{
    /** @param array<string, mixed> $input */
    public function create(array $input, User $creator, ?Closure $configure = null, ?bool $scheduledBackup = null): HostingAccount
    {
        return DB::transaction(function () use ($input, $creator, $configure, $scheduledBackup): HostingAccount {
            $package = null;
            if (! empty($input['hosting_package_id'])) {
                $package = HostingPackage::query()->whereKey($input['hosting_package_id'])->where('is_active', true)->lockForUpdate()->first();
                if ($package === null) {
                    throw ValidationException::withMessages(['hosting_package_id' => 'The selected package is no longer available.']);
                }
            }

            $account = new HostingAccount(collect($input)->only([
                'contact_name', 'contact_email', 'username', 'primary_domain', 'php_version',
            ])->all());
            if ($account->php_version === 'default') {
                $account->php_version = WebsitePhpDefault::version();
            }
            $account->document_root = $input['document_root'] ?? '/home/'.$account->username.'/public_html';
            $account->ssl_requested = (bool) ($input['ssl_requested'] ?? false);
            $account->pending_password_hash = HostingAccount::linuxPasswordHash((string) $input['password']);
            $account->ssh_enabled = (bool) ($input['ssh_enabled'] ?? false);
            if ($package !== null) {
                $account->hosting_package_id = $package->id;
                $account->package_snapshot = $package->accountSnapshot();
                $account->php_max_children = $package->php_max_children;
                $account->request_timeout = $package->request_timeout;
                $account->open_files = $package->open_files;
            }
            $configure?->__invoke($account, $package);
            foreach (app()->tagged(HostingAccountCreationProvider::class) as $provider) {
                $provider->configure($account, $package, $input, $creator);
            }
            $account->status = HostingAccount::STATUS_PENDING;
            $account->created_by = $creator->id;
            $account->save();

            $shouldScheduleBackup = $scheduledBackup ?? (bool) ($input['scheduled_backup'] ?? ($package?->backup_enabled ?? false));
            if ($shouldScheduleBackup) {
                ScheduledBackups::enroll((int) $account->id);
            }

            return $account;
        }, 3);
    }
}
