<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailServerState extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['verified' => 'boolean', 'facts' => 'array', 'checked_at' => 'datetime'];
    }

    public function forwardRecipientLimit(): int
    {
        return max(0, min(20, (int) ($this->facts['configuration']['dovecot']['sieve_max_redirects'] ?? 4)));
    }

    public function localManagementReady(): bool
    {
        return ($this->facts['jkt_local_management'] ?? false) === true
            && $this->checked_at?->greaterThan(now()->subMinutes(3));
    }

    public function ready(): bool
    {
        return $this->verified && $this->checked_at && $this->checked_at->greaterThan(now()->subMinutes(3));
    }
}
