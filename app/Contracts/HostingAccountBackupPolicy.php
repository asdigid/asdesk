<?php

namespace App\Contracts;

use App\Models\HostingAccount;

interface HostingAccountBackupPolicy
{
    public function allows(HostingAccount $account): bool;
}
