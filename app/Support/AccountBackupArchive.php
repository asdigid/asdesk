<?php

namespace App\Support;

use App\Models\AccountOperation;
use App\Models\HostingAccount;

final class AccountBackupArchive
{
    public static function path(AccountOperation $operation): ?string
    {
        if ($operation->action !== 'backup' || $operation->status !== 'succeeded') {
            return null;
        }

        $username = (string) $operation->account_username;
        $id = (int) $operation->id;
        if (! preg_match('/\A[a-z][a-z0-9_]{2,15}\z/', $username) || $id < 1) {
            return null;
        }

        $saved = data_get($operation->payload, 'backup_storage.archive_path');
        $vault = '/var/lib/asdesk-backups/'.$id.'.tar.gz';
        if ($saved === $vault) {
            return $vault;
        }
        $account = preg_quote($username, '~');
        $storage = data_get($operation->payload, 'backup_storage.storage');
        $filename = '(?:asdesk-'.$account.'-[0-9]{8}-[0-9]{6}Z-)?'.$id.'\.tar\.gz';
        if ($storage === 'deleted_account') {
            return is_string($saved) && preg_match('~\A/backup/deleted-account/'.$account.'/'.$filename.'\z~', $saved)
                ? $saved
                : null;
        }

        $folder = match ($storage) {
            'admin_manual' => 'admin/'.$account,
            'user_manual' => 'user/'.$account.'/manual',
            'user_scheduled' => 'user/'.$account.'/scheduled',
            default => $account,
        };
        if ($folder === $account) {
            $filename = $id.'\.tar\.gz';
        }
        if (is_string($saved)
            && preg_match('~\A/(?:backup|mnt|srv/backups|var/backups/asdesk|var/lib/asdesk-backups)(?:/[A-Za-z0-9_-]+)*/'
                .$folder.'/'.$filename.'\z~', $saved)) {
            return $saved;
        }

        // Compatibility for backups created before their configured path was recorded.
        return '/var/lib/asdesk-backups/'.$id.'.tar.gz';
    }

    public static function available(AccountOperation $operation): bool
    {
        $path = self::path($operation);
        if ($path === null) {
            return false;
        }

        clearstatcache(true, $path);
        $parent = dirname($path);
        $directory = @lstat($parent);
        $archive = @lstat($path);
        if ($directory === false || $archive === false || is_link($parent) || is_link($path)
            || ! is_dir($parent) || ! is_file($path) || (($archive['mode'] & 0170000) !== 0100000)
            || (($directory['mode'] & 0022) !== 0) || (($archive['mode'] & 0022) !== 0)
            || $archive['nlink'] !== 1) {
            return false;
        }

        $accountId = (int) $operation->hosting_account_id;
        $account = $accountId > 0 ? HostingAccount::query()->find($accountId) : null;
        if ($account && $account->username !== $operation->account_username) {
            return false;
        }
        $identity = $account && function_exists('posix_getpwnam') ? posix_getpwnam($account->username) : false;
        $uid = is_array($identity) ? ($identity['uid'] ?? null) : null;
        $storage = data_get($operation->payload, 'backup_storage.storage');
        $isVault = $storage === 'deleted_account' || $path === '/var/lib/asdesk-backups/'.(int) $operation->id.'.tar.gz';
        if (! $account && ! $isVault) {
            return false;
        }
        $adminManual = $storage === 'admin_manual';
        $ownerAllowed = ($isVault || $adminManual) ? $archive['uid'] === 0 : ($archive['uid'] === 0 || (is_int($uid) && $archive['uid'] === $uid));
        $directoryAllowed = ($isVault || $adminManual) ? $directory['uid'] === 0 : ($directory['uid'] === 0 || (is_int($uid) && $directory['uid'] === $uid));

        return $ownerAllowed && $directoryAllowed && is_readable($path);
    }
}
