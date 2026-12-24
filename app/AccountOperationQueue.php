<?php

namespace App;

use App\Contracts\AccountOperationQueuePolicy;
use App\Models\AccountOperation;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\HostingPackage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccountOperationQueue
{
    /** @param array<string, mixed> $changes */
    public function enqueue(HostingAccount $account, string $action, array $changes, string $confirmation, int $actor): AccountOperation
    {
        if ($action === 'delete') {
            $changes = ['delete_scope' => 'account_owned_resources_v1'];
        }

        return DB::transaction(function () use ($account, $action, $changes, $confirmation, $actor): AccountOperation {
            $current = HostingAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            if ($action === 'php-default') {
                $reason = $this->phpVersionSkipReason($current, $changes['php_version']);
                if ($reason !== null) {
                    throw ValidationException::withMessages(['account' => $reason]);
                }
                $changes += $this->currentEditableSettings($current);
                $action = 'edit';
            }
            $allowed = match ($action) {
                'dedicated_ip', 'edit', 'delete', 'backup', 'restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components', 'fix_permissions', 'ownership_review', 'repair_ownership' => ['active', 'ssl_pending', 'suspended'],
                'credentials', 'suspend', 'ssl' => ['active', 'ssl_pending'],
                'resume' => ['suspended'],
                default => [],
            };
            if (! in_array($current->status, $allowed, true)) {
                throw ValidationException::withMessages(['account' => 'This action is unavailable while the account is pending, provisioning, failed, or in an incompatible state.']);
            }
            if (AccountOperation::query()->where('hosting_account_id', $current->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['account' => 'Another operation is already queued or running for this account.']);
            }
            if ($action === 'edit' && $current->ssl_requested && ! $changes['ssl_requested']) {
                throw ValidationException::withMessages(['ssl_requested' => 'SSL cannot be disabled here. Existing certificates are preserved.']);
            }
            if ($action === 'edit' && $current->status === 'suspended' && ($changes['php_version'] !== $current->php_version || $changes['ssl_requested'] !== $current->ssl_requested)) {
                throw ValidationException::withMessages(['account' => 'Reactivate the account before changing PHP or SSL.']);
            }
            if ($action === 'ssl' && ! $current->ssl_requested) {
                throw ValidationException::withMessages(['account' => 'Enable SSL through Edit Account first.']);
            }
            if ($action === 'delete' && $confirmation !== $current->username) {
                throw ValidationException::withMessages(['confirmation' => 'Type the exact Linux username to confirm deletion.']);
            }
            if ($action === 'edit' && ($changes['document_root'] ?? $current->document_root) !== $current->document_root) {
                if ($current->status === 'suspended') {
                    throw ValidationException::withMessages(['document_root' => 'Reactivate the account before changing its document root.']);
                }
                if (DomainOperation::query()->whereIn('hosting_domain_id', HostingDomain::query()->select('id')->where('hosting_account_id', $current->id))->whereIn('status', ['queued', 'running'])->exists()) {
                    throw ValidationException::withMessages(['document_root' => 'Wait for pending domain operations before changing the document root.']);
                }
            }
            if ($action === 'edit') {
                $changes['php_ini'] ??= null;
                if ($current->status === 'suspended' && $changes['php_ini'] !== $current->php_ini) {
                    throw ValidationException::withMessages(['php_ini' => 'Reactivate the account before changing its PHP limits.']);
                }
                if ($changes['hosting_package_id'] !== $current->hosting_package_id) {
                    $package = $changes['hosting_package_id'] === null ? null : HostingPackage::query()->whereKey($changes['hosting_package_id'])->where('is_active', true)->lockForUpdate()->first();
                    if ($changes['hosting_package_id'] !== null && $package === null) {
                        throw ValidationException::withMessages(['hosting_package_id' => 'The selected package is no longer available.']);
                    }
                    $changes['package_snapshot'] = $package?->accountSnapshot();
                    $changes['php_max_children'] = $package?->php_max_children;
                    $changes['request_timeout'] = $package?->request_timeout;
                    $changes['open_files'] = $package?->open_files;
                } else {
                    foreach (['package_snapshot', 'php_max_children', 'request_timeout', 'open_files'] as $key) {
                        $changes[$key] = $current->$key;
                    }
                }
                if ($current->status === 'suspended' && ($changes['hosting_package_id'] !== $current->hosting_package_id || $changes['ssh_enabled'] !== $current->ssh_enabled)) {
                    throw ValidationException::withMessages(['account' => 'Reactivate the account before changing its package or SSH access.']);
                }
            }
            $policies = app()->tagged(AccountOperationQueuePolicy::class);
            foreach ($policies as $policy) {
                $policy->validate($current, $action, $changes);
            }
            $before = $current->only(['php_ini', 'id', 'username', 'primary_domain', 'php_version', 'document_root', 'ssl_requested', 'contact_email', 'contact_name', 'status', 'ssh_enabled', 'hosting_package_id', 'package_snapshot', 'php_max_children', 'request_timeout', 'open_files']);
            foreach ($policies as $policy) {
                $before = array_replace($before, $policy->beforeSnapshot($current));
            }
            $operation = new AccountOperation;
            $operation->hosting_account_id = $current->id;
            $operation->account_username = $current->username;
            $operation->action = $action;
            $operation->payload = [
                'before' => $before,
                'changes' => $changes,
                'confirmation' => $confirmation,
            ];
            $operation->requested_by = $actor;
            $operation->status = 'queued';
            $operation->stage = 'queued';
            $operation->save();
            foreach (app()->tagged(AccountOperationQueuePolicy::class) as $policy) {
                $policy->afterQueued($current, $action, $changes, $actor, $operation);
            }

            return $operation;
        }, 3);
    }

    private function phpVersionSkipReason(HostingAccount $account, string $version): ?string
    {
        if (! in_array($account->status, ['active', 'ssl_pending'], true)) {
            return 'The account must be active to change PHP.';
        }

        return $account->php_version === $version ? 'Already uses PHP '.$version.'.' : null;
    }

    /** @return array<string, mixed> */
    private function currentEditableSettings(HostingAccount $account): array
    {
        $settings = $account->only([
            'contact_name', 'contact_email', 'php_version', 'php_ini', 'document_root',
            'ssl_requested', 'ssh_enabled', 'hosting_package_id',
        ]);
        foreach (app()->tagged(AccountOperationQueuePolicy::class) as $policy) {
            $settings = array_replace($settings, $policy->editableSettings($account));
        }

        return $settings;
    }
}
