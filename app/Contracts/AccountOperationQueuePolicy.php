<?php

namespace App\Contracts;

use App\Models\AccountOperation;
use App\Models\HostingAccount;

interface AccountOperationQueuePolicy
{
    /** @return array<string, mixed> */
    public function beforeSnapshot(HostingAccount $account): array;

    /** @return array<string, mixed> */
    public function editableSettings(HostingAccount $account): array;

    /** @param array<string, mixed> $changes */
    public function validate(HostingAccount $account, string $action, array $changes): void;

    /** @param array<string, mixed> $changes */
    public function afterQueued(HostingAccount $account, string $action, array $changes, int $actor, AccountOperation $operation): void;
}
