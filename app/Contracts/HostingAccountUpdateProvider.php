<?php

namespace App\Contracts;

use App\Models\HostingAccount;

interface HostingAccountUpdateProvider
{
    /** @return array<string, array<int, mixed>> */
    public function rules(HostingAccount $account): array;

    /** @param array<string, mixed> $validated */
    public function changes(HostingAccount $account, array $validated): array;
}
