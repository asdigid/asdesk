<?php

namespace App\Contracts;

use App\Models\HostingAccount;
use App\Models\User;

interface AccountLoginConflictProvider
{
    public function hasConflict(HostingAccount $account, ?User $candidate): bool;

    public function conflictMessage(): string;
}
