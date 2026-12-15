<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountOperation extends Model
{
    /** @var list<string> */
    protected $hidden = ['payload'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class, 'hosting_account_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function backupFilename(): string
    {
        $timestamp = $this->created_at?->copy()->utc()->format('Ymd-His').'Z';

        return 'asdesk-'.$this->account_username.'-'.($this->created_at === null ? 'undated' : $timestamp).'-'.$this->id.'.tar.gz';
    }

    public function actionLabel(): string
    {
        return match ($this->action) {
            'ownership_review' => 'Review website ownership',
            'repair_ownership' => 'Repair website ownership',
            'fix_permissions' => 'Fix website permissions',
            'edit' => 'Update account',
            'credentials' => 'Change account credentials',
            'suspend' => 'Suspend account',
            'resume' => 'Reactivate account',
            'dedicated_ip' => 'Change hosting IP',
            'ssl' => 'Request SSL',
            'delete' => 'Delete account',
            'backup' => 'Create account backup',
            'wordpress' => 'Install WordPress',
            'restore_review' => 'Review account restore',
            'restore_mailbox' => 'Restore mailbox messages',
            'restore_database' => 'Restore database',
            'restore_files' => 'Restore website files',
            'restore_components' => 'Restore selected account components',
            default => 'Account operation',
        };
    }
}
