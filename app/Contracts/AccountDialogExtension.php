<?php

namespace App\Contracts;

use App\Models\HostingAccount;

interface AccountDialogExtension
{
    /** @return list<string> */
    public function relations(): array;

    /** @return array<string, string> */
    public function summaryFields(HostingAccount $account): array;

    /** @return array<string, mixed> */
    public function dialogData(HostingAccount $account): array;

    /** @return list<string> */
    public function editFields(): array;
}
