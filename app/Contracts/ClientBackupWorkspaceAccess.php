<?php

namespace App\Contracts;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

interface ClientBackupWorkspaceAccess
{
    public function handlesRequest(Request $request): bool;

    public function workspaceRouteName(): string;

    /** @return Builder<HostingAccount> */
    public function accounts(Request $request): Builder;

    public function allowsOperation(Request $request, AccountOperation $operation, HostingAccount $account): bool;
}
