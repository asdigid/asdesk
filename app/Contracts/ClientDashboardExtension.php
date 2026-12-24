<?php

namespace App\Contracts;

use App\Models\HostingAccount;

interface ClientDashboardExtension
{
    /** @return array<string, mixed> */
    public function data(HostingAccount $account, string $period): array;
}
