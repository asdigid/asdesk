<?php

namespace App\Contracts;

use App\Models\HostingAccount;
use Illuminate\Database\Eloquent\Builder;

interface HostingAccountLimitsExtension
{
    /** @param Builder<HostingAccount> $query */
    public function prepare(Builder $query): void;

    /** @return list<string> */
    public function headers(): array;

    /** @return list<string> */
    public function values(HostingAccount $account): array;
}
