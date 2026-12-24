<?php

namespace App\Contracts;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

interface WorkspaceAccessProvider
{
    public function workspaceKey(): string;

    public function canAccessWorkspace(User $user): bool;

    public function extendClientAccounts(Builder $accounts, User $user): void;
}
