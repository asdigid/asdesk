<?php

namespace App\Support;

use App\Models\HostingAccount;
use App\Models\User;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class LinuxClientLogin
{
    public function authenticateContactEmail(string $email, #[\SensitiveParameter] string $password): ?User
    {
        $account = $this->accountForContactEmail($email);

        return $account === null ? null : $this->authenticate($account->username, $password, $email);
    }

    private function accountForContactEmail(string $email): ?HostingAccount
    {
        if (User::query()->where('email', $email)->whereNull('linux_hosting_account_id')->exists()) {
            return null;
        }

        $accounts = HostingAccount::query()->whereRaw('LOWER(contact_email) = ?', [$email])
            ->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->limit(2)->get();

        return $accounts->count() === 1 ? $accounts->first() : null;
    }

    public function authenticate(#[\SensitiveParameter] string $username, #[\SensitiveParameter] string $password, ?string $contactEmail = null): ?User
    {
        if (strlen($password) > 1024 || str_contains($password, "\0")) {
            return null;
        }

        $account = HostingAccount::query()->where('username', $username)
            ->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->first();
        if ($account === null) {
            return null;
        }

        try {
            $result = Process::timeout(8)->quietly()->input($username."\n".$password)
                ->run(['/usr/bin/sudo', '-n', '/usr/local/libexec/asdesk-agent/client-pam-auth']);
        } catch (ProcessTimedOutException) {
            return null;
        }

        if ($result->exitCode() !== 0) {
            return null;
        }

        return DB::transaction(function () use ($account, $username, $contactEmail): ?User {
            $current = HostingAccount::query()->whereKey($account->id)->where('username', $username)
                ->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->lockForUpdate()->first();
            if ($current === null || ($contactEmail !== null && ! $current->is($this->accountForContactEmail($contactEmail)))) {
                return null;
            }

            $user = User::query()->where('linux_hosting_account_id', $current->id)->first();

            return $user ?? User::query()->forceCreate([
                'linux_hosting_account_id' => $current->id,
                'name' => $current->contact_name ?: $username,
                'email' => 'hosting-'.$current->id.'-'.Str::random(24).'@linux-login.invalid',
                'password' => Str::random(48),
                'is_active' => true,
                'is_admin' => false,
            ]);
        }, 3);
    }
}
