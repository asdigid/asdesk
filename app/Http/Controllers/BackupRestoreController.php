<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\DnsZone;
use App\Models\HostingAccount;
use App\Models\MailResource;
use App\Support\AccountBackupArchive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BackupRestoreController extends Controller
{
    private const TYPES = ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'manual' => 'Manual / older backups'];

    public function index(Request $request): View
    {
        $input = $request->validate([
            'mode' => ['nullable', Rule::in(['account', 'date'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'review' => ['nullable', 'integer', 'min:1'],
            'account' => ['nullable', 'integer', 'min:1'],
            'backup' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', Rule::in(array_keys(self::TYPES))],
            'migration' => ['nullable', 'boolean'],
        ]);
        $review = isset($input['review']) ? AccountOperation::query()->where('action', 'restore_review')->findOrFail($input['review']) : null;

        $report = $review?->status === 'succeeded' ? ($review->payload['restore_review'] ?? null) : null;
        $sourceBackup = $report ? AccountOperation::query()->where('action', 'backup')->where('hosting_account_id', $review->hosting_account_id)->find($report['source_backup_id'] ?? null) : null;

        $accounts = HostingAccount::query()->whereIn('status', ['active', 'ssl_pending', 'suspended'])
            ->orderBy('username')->get(['id', 'username', 'primary_domain']);
        $account = $accounts->firstWhere('id', (int) ($input['account'] ?? 0));
        $mode = $input['mode'] ?? 'account';
        $date = $input['date'] ?? null;
        $type = $input['type'] ?? null;
        $backups = null;
        $tags = collect();
        $sizes = [];
        $dates = collect();
        $eligible = AccountOperation::query()->where('action', 'backup')->where('status', 'succeeded')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('hosting_accounts')
                ->whereColumn('hosting_accounts.id', 'account_operations.hosting_account_id')
                ->whereColumn('hosting_accounts.username', 'account_operations.account_username')
                ->whereIn('hosting_accounts.status', ['active', 'ssl_pending', 'suspended']))
            ->where(fn ($query) => $query->whereNull('payload->backup_deletion->local_deleted')->orWhere('payload->backup_deletion->local_deleted', false))
            ->where(fn ($query) => $query->whereNull('payload->backup_deletion->pending_operation_id')->orWhere('payload->backup_deletion->pending_operation_id', 0));
        if ($mode === 'date') {
            $dates = (clone $eligible)->toBase()->selectRaw('DATE(created_at) AS backup_date')
                ->whereNotNull('created_at')->distinct()->orderByDesc('backup_date')->pluck('backup_date');
        }
        if (($mode === 'account' && $account) || ($mode === 'date' && $date !== null)) {
            $query = clone $eligible;
            if ($mode === 'account') {
                $query->where('hosting_account_id', $account->id);
            } else {
                $query->whereDate('created_at', $date);
            }
            $membership = DB::table('asdig_scheduled_backup_copies')->select('account_operation_id');
            if ($type === 'manual') {
                $query->whereNotIn('id', $membership);
            } elseif ($type !== null) {
                $query->whereIn('id', $membership->where('frequency', $type));
            }
            if (isset($input['backup'])) {
                $query->whereKey($input['backup']);
            }
            $backups = $query->latest('created_at')->latest('id')->paginate(20)->appends(array_filter([
                'mode' => $mode, 'account' => $mode === 'account' ? $account->id : null,
                'date' => $mode === 'date' ? $date : null, 'type' => $type,
            ]));
            $tags = DB::table('asdig_scheduled_backup_copies')->whereIn('account_operation_id', $backups->getCollection()->modelKeys())
                ->get()->groupBy('account_operation_id');
            foreach ($backups as $backup) {
                $sizes[$backup->id] = $this->archiveSize($backup);
            }
        }

        $dnsNames = collect($report['components'] ?? [])->pluck('name')
            ->filter(fn ($name) => preg_match('/\Adns-([a-z0-9.-]+)\.zone\z/', $name))
            ->map(fn ($name) => substr($name, 4, -5));
        $dnsZones = $dnsNames->isEmpty() ? collect() : DnsZone::query()
            ->where('editable', true)->whereIn('name', $dnsNames)->orderBy('name')->get(['id', 'name']);

        $restoreDomains = collect();
        if ($report && $review?->account) {
            $primaryDomain = $report['target_domain'] ?? $review->account->primary_domain;
            if (is_string($primaryDomain) && $primaryDomain !== '') {
                $restoreDomains->push(['name' => $primaryDomain, 'kind' => 'primary']);
            }
            foreach (($report['archived_websites'] ?? []) as $domain => $website) {
                if (is_string($domain) && $domain !== $primaryDomain && is_array($website)) {
                    $restoreDomains->push(['name' => $domain, 'kind' => $website['kind'] ?? 'additional']);
                }
            }
        }
        $componentOperations = collect();
        if ($review?->hosting_account_id && is_int($report['source_backup_id'] ?? null)
            && is_string($report['source_sha256'] ?? null)) {
            $componentOperations = AccountOperation::query()->where('action', 'restore_components')
                ->where('hosting_account_id', $review->hosting_account_id)
                ->where(fn ($query) => $query->where('payload->changes->review_id', $review->id)
                    ->orWhere(fn ($matchingBackup) => $matchingBackup
                        ->where('payload->changes->backup_id', $report['source_backup_id'])
                        ->where('payload->changes->revision', $report['source_sha256'])))
                ->latest('id')->limit(100)->get();
        }

        return view('backup-restore', [
            'dnsZones' => $dnsZones,
            'activeMailboxes' => $review?->hosting_account_id ? MailResource::query()->where('kind', 'mailbox')
                ->where('hosting_account_id', $review->hosting_account_id)->where('managed', true)->where('present', true)
                ->where('status', 'active')->pluck('name')->all() : [],
            'componentOperations' => $componentOperations,
            'accounts' => $accounts,
            'mode' => $mode,
            'dates' => $dates,
            'selectedDate' => $date,
            'selectedAccount' => $account,
            'selectedType' => $type,
            'types' => self::TYPES,
            'backups' => $backups,
            'backupTags' => $tags,
            'archiveSizes' => $sizes,
            'reviews' => AccountOperation::query()->whereIn('action', ['restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components'])->latest('id')->limit(10)->get(),
            'review' => $review,
            'report' => $report,
            'restoreDomains' => $restoreDomains,
            'sourceBackup' => $sourceBackup,
            'pendingOperation' => $review?->hosting_account_id ? AccountOperation::query()->where('hosting_account_id', $review->hosting_account_id)->whereIn('status', ['queued', 'running'])->latest('id')->first() : null,
            'migrationMode' => (bool) ($input['migration'] ?? false) || (bool) ($report['staged_migration'] ?? false),
        ]);
    }

    private function archiveSize(AccountOperation $backup): ?int
    {
        $path = AccountBackupArchive::path($backup);
        if ($path === null || ! AccountBackupArchive::available($backup)) {
            return null;
        }
        $size = @filesize($path);

        return $size === false || $size < 1 ? null : $size;
    }
}
