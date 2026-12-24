<?php

namespace App\Contracts;

use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\Models\User;

interface HostingAccountCreationProvider
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array;

    /** @param array<string, mixed> $input */
    public function configure(HostingAccount $account, ?HostingPackage $package, array $input, User $creator): void;
}
