<?php

namespace App\Contracts;

use App\Models\HostingAccount;

interface HostingAccountDirectoryProvider
{
    /** @return array<string, mixed> */
    public function viewData(string $context): array;

    /** @return list<string> */
    public function exportHeaders(): array;

    /** @return list<string> */
    public function exportValues(HostingAccount $account): array;

    /** @return list<string> */
    public function exportRelations(): array;
}
