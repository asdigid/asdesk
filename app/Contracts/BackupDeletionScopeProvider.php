<?php

namespace App\Contracts;

use App\Models\AccountOperation;
use Illuminate\Support\Collection;

interface BackupDeletionScopeProvider
{
    public function workspaceKey(): string;

    /**
     * @param  Collection<int, AccountOperation>  $backups
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function scopedPayload(array $payload, Collection $backups, int $workspaceAccountId): array;
}
