<?php

namespace App\Http\Controllers;

use App\Http\Requests\BulkAccountOperationRequest;
use App\Http\Requests\BulkAccountSelectionRequest;
use App\Http\Requests\StoreAccountCredentialsRequest;
use App\Http\Requests\StoreAccountOperationRequest;
use App\Http\Requests\UpdateHostingAccountRequest;
use App\Models\AccountOperation;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\HostingPackage;
use App\Models\MailResource;
use App\Models\Reseller;
use App\ResellerUsage;
use App\WebsitePhpDefault;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AccountOperationController extends Controller
{
    public function create(Request $request, HostingAccount $hostingAccount): View
    {
        $deleting = $request->routeIs('admin.account-operations.delete');
        $showHistory = ! $deleting && $request->boolean('history');
        $operations = AccountOperation::query()
            ->where('hosting_account_id', $hostingAccount->id)
            ->orderByDesc('id');

        $statuses = [
            'queued' => 'Queued',
            'running' => 'Running',
            'succeeded' => 'Succeeded',
            'failed' => 'Failed',
        ];
        $status = $request->query('status');
        $status = $showHistory && is_string($status) && isset($statuses[$status]) ? $status : null;
        $historyQuery = ['history' => 1];
        if ($status !== null) {
            $operations->where('status', $status);
            $historyQuery['status'] = $status;
        }

        return view('account-management', [
            'account' => $hostingAccount,
            'deleting' => $deleting,
            'showHistory' => $showHistory,
            'statuses' => $statuses,
            'status' => $status,
            'operations' => $showHistory
                ? $operations->simplePaginate(20)->appends($historyQuery)
                : ($deleting ? collect() : $operations->limit(5)->get()),
        ]);
    }

    public function edit(HostingAccount $hostingAccount): View
    {
        return view('account-edit', [
            'account' => $hostingAccount,
            'packages' => HostingPackage::query()->where('is_active', true)->orWhere('id', $hostingAccount->hosting_package_id)->orderBy('name')->get(),
            'resellers' => Reseller::query()->where('is_active', true)->orWhere('id', $hostingAccount->reseller_id)->orderBy('name')->get(),
        ]);
    }

    public function update(UpdateHostingAccountRequest $request, HostingAccount $hostingAccount): RedirectResponse|JsonResponse
    {
        $changes = $request->safe()->only(['contact_name', 'contact_email', 'php_version']);
        $changes['php_ini'] = $request->boolean('php_ini_reset') ? null : ($request->has('php_ini') ? array_map('intval', $request->validated('php_ini') ?? []) : $hostingAccount->php_ini);
        $changes['document_root'] = $request->validated('document_root') ?? $hostingAccount->document_root;
        $changes['ssl_requested'] = $request->boolean('ssl_requested');
        $changes['ssh_enabled'] = $request->has('ssh_enabled') ? $request->boolean('ssh_enabled') : (bool) $hostingAccount->ssh_enabled;
        $changes['hosting_package_id'] = $request->has('hosting_package_id') ? ($request->filled('hosting_package_id') ? (int) $request->validated('hosting_package_id') : null) : $hostingAccount->hosting_package_id;
        $changes['reseller_id'] = $request->has('reseller_id') ? ($request->filled('reseller_id') ? (int) $request->validated('reseller_id') : null) : $hostingAccount->reseller_id;

        return $this->queue($hostingAccount, 'edit', $changes, '', $request->user()->id);
    }

    public function credentials(StoreAccountCredentialsRequest $request, HostingAccount $hostingAccount): RedirectResponse|JsonResponse
    {
        $changes = ['ssh_enabled' => $request->boolean('ssh_enabled'), 'password_hash' => $request->filled('password') ? HostingAccount::linuxPasswordHash($request->validated('password')) : null];

        return $this->queue($hostingAccount, 'credentials', $changes, '', $request->user()->id);
    }

    public function store(StoreAccountOperationRequest $request, HostingAccount $hostingAccount): RedirectResponse|JsonResponse
    {
        $action = $request->validated('action');
        $changes = [];
        if ($action === 'ownership_review' && $request->validated('ownership_mode') === 'reassign') {
            $changes['reassign_ownership'] = true;
        }
        if ($action === 'ownership_review' && in_array('fix_permissions', $request->validated('repairs', []), true)) {
            $changes['fix_permissions_after'] = true;
        }
        if ($action === 'repair_ownership') {
            $review = AccountOperation::query()->whereKey($request->validated('ownership_review_id'))
                ->where('hosting_account_id', $hostingAccount->id)->where('requested_by', $request->user()->id)
                ->where('action', 'ownership_review')->where('status', 'succeeded')->first();
            if ($review === null) {
                throw ValidationException::withMessages([
                    'ownership_review_id' => 'This ownership review is unavailable. Start a new review for this account.',
                ]);
            }
            $changes['ownership_review_id'] = $review->id;
            if (($review->payload['changes']['reassign_ownership'] ?? false) === true) {
                $changes['reassign_ownership'] = true;
            }
            if (($review->payload['changes']['fix_permissions_after'] ?? false) === true) {
                $changes['fix_permissions_after'] = true;
            }
        }

        return $this->queue($hostingAccount, $action, $changes, $action === 'delete' ? $hostingAccount->username : '', $request->user()->id);
    }

    public function backupAccount(Request $request): RedirectResponse|JsonResponse
    {
        $input = $request->validate([
            'hosting_account_ids' => ['required', 'array', 'min:1', 'max:100'],
            'hosting_account_ids.*' => ['required', 'integer', 'distinct', 'exists:hosting_accounts,id'],
        ]);
        $identifiers = array_map('intval', $input['hosting_account_ids']);
        sort($identifiers);
        $operations = DB::transaction(function () use ($identifiers, $request): array {
            $operations = [];
            foreach ($identifiers as $identifier) {
                $account = HostingAccount::query()->findOrFail($identifier);
                try {
                    $operation = $this->enqueue($account, 'backup', [], '', $request->user()->id);
                } catch (ValidationException $error) {
                    throw ValidationException::withMessages(['hosting_account_ids' => $account->username.': '.collect($error->errors())->flatten()->implode(' ')]);
                }
                $operations[] = ['id' => $operation->id, 'account' => $account->username];
            }

            return $operations;
        });
        if ($request->expectsJson()) {
            return response()->json(['operations' => $operations], 202)->header('Cache-Control', 'no-store, private');
        }

        return redirect()->route('admin.account-backups.index')->with('status', count($operations).' account backups queued. Each account has a separate backup; backups run one at a time.');
    }

    public function reviewBackup(AccountOperation $backup): RedirectResponse|JsonResponse
    {
        abort_unless($backup->action === 'backup' && $backup->status === 'succeeded', 404);
        if ($backup->account === null) {
            throw ValidationException::withMessages(['backup' => 'This account no longer exists. Automatic account recreation is not available yet.']);
        }

        $this->rejectPendingRestore($backup->account);

        return DB::transaction(function () use ($backup): RedirectResponse|JsonResponse {
            $source = AccountOperation::query()->whereKey($backup->id)->lockForUpdate()->firstOrFail();
            $this->requireAvailableBackup($source);

            return $this->queue($backup->account, 'restore_review', ['backup_id' => $backup->id], '', request()->user()->id);
        });
    }

    public function restoreFiles(Request $request, AccountOperation $review): RedirectResponse|JsonResponse
    {
        $confirmation = $request->boolean('migration') ? 'COPY' : 'RESTORE';
        $request->validate(['confirmation' => ['required', 'in:'.$confirmation], 'acknowledge' => ['accepted']]);
        abort_unless($review->action === 'restore_review' && $review->status === 'succeeded', 404);
        $report = $review->payload['restore_review'] ?? [];
        if ($review->account === null || ! is_int($report['source_backup_id'] ?? null) || ! is_string($report['source_sha256'] ?? null)) {
            throw ValidationException::withMessages(['review' => 'Run a new restore review for an existing account first.']);
        }

        $this->rejectPendingRestore($review->account);

        return DB::transaction(function () use ($review, $report, $request): RedirectResponse|JsonResponse {
            $source = AccountOperation::query()->whereKey($report['source_backup_id'])->lockForUpdate()->firstOrFail();
            $this->requireAvailableBackup($source);

            return $this->queue($review->account, 'restore_files', [
                'backup_id' => $report['source_backup_id'], 'review_id' => $review->id, 'revision' => $report['source_sha256'],
            ], 'RESTORE', $request->user()->id);
        });
    }

    public function restoreComponents(Request $request, AccountOperation $review, bool $recreateMissingMailboxes = false): RedirectResponse|JsonResponse
    {
        $confirmation = $request->boolean('migration') ? 'COPY' : 'RESTORE';
        $input = $request->validate([
            'confirmation' => ['required', 'in:'.$confirmation],
            'acknowledge' => ['accepted'],
            'website' => ['sometimes', 'boolean'],
            'restore_missing_files' => ['sometimes', 'boolean'],
            'restore_website_domains' => ['sometimes', 'boolean'],
            'restore_custom_dns' => ['sometimes', 'boolean'],
            'restore_domain' => ['sometimes', 'string', 'max:253'],
            'mail_domain_scope' => ['sometimes', 'string', 'max:253'],
            'restore_dns_domain' => ['sometimes', 'string', 'max:253'],
            'website_domains' => ['sometimes', 'array', 'list', 'min:1', 'max:100'],
            'website_domains.*' => ['required', 'string', 'distinct', 'max:253'],
            'website_file_domain' => ['sometimes', 'string', 'max:253'],
            'website_files' => ['sometimes', 'array', 'list', 'min:1', 'max:100'],
            'website_files.*' => ['required', 'string', 'distinct', 'max:1024'],
            'restore_access' => ['sometimes', 'boolean'],
            'restore_mail_resources' => ['sometimes', 'boolean'],
            'replace_credentials' => ['sometimes', 'boolean'],
            'databases' => ['sometimes', 'array', 'max:100'],
            'databases.*' => ['nullable', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/', 'distinct'],
            'databases_as_is' => ['sometimes', 'array', 'list', 'max:100'],
            'databases_as_is.*' => ['required', 'string', 'distinct', 'regex:/\A[a-z][a-z0-9_]{2,63}\z/'],
            'mailboxes' => ['sometimes', 'array', 'max:100'],
            'mailboxes.*' => ['string', 'distinct', 'max:254', 'regex:/\A[a-z0-9][a-z0-9._+\-]*@[a-z0-9][a-z0-9.\-]+\z/'],
        ]);
        abort_unless($review->action === 'restore_review' && $review->status === 'succeeded', 404);
        $report = $review->payload['restore_review'] ?? [];
        if (! $review->account || ! is_int($report['source_backup_id'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $report['source_sha256'] ?? '')) {
            throw ValidationException::withMessages(['review' => 'Run a verified restore review first.']);
        }
        $restoreWebsiteDomains = $request->boolean('restore_website_domains');
        $restoreDomain = $input['restore_domain'] ?? null;
        if ($restoreDomain !== null && $restoreDomain !== ($report['target_domain'] ?? null)
            && ! array_key_exists($restoreDomain, $report['archived_websites'] ?? [])) {
            throw ValidationException::withMessages(['restore_domain' => 'Choose a domain from the verified backup.']);
        }
        if ($restoreWebsiteDomains) {
            abort_unless($request->user()->is_admin, 403);
            if (empty($report['archived_websites']) || ($restoreDomain !== null
                && ! array_key_exists($restoreDomain, $report['archived_websites']))) {
                throw ValidationException::withMessages(['restore_website_domains' => 'Review a backup with recoverable website domains first.']);
            }
        }
        $restoreCustomDns = $request->boolean('restore_custom_dns');
        if ($restoreCustomDns) {
            abort_unless($request->user()->is_admin, 403);
            if (empty($report['custom_dns_record_count'])) {
                throw ValidationException::withMessages(['restore_custom_dns' => 'Review a backup containing custom TXT records first.']);
            }
        }
        $websiteDomains = $input['website_domains'] ?? [];
        if ($restoreWebsiteDomains && $restoreDomain !== null) {
            $websiteDomains = [$restoreDomain];
        }
        $website = $request->boolean('website') || $request->boolean('restore_missing_files') || $restoreWebsiteDomains;
        $allowedWebsiteDomains = $restoreWebsiteDomains
            ? array_keys($report['archived_websites'] ?? [])
            : array_keys($report['restorable_websites'] ?? []);
        if ($websiteDomains && (! $website || array_diff($websiteDomains, $allowedWebsiteDomains))) {
            throw ValidationException::withMessages(['website_domains' => 'Choose eligible websites from the verified backup.']);
        }
        $websiteFiles = $input['website_files'] ?? [];
        $restoreMissingFiles = $request->boolean('restore_missing_files');
        $websiteFileDomain = $input['website_file_domain'] ?? ($restoreMissingFiles ? $restoreDomain : null);
        $hasWebsiteRestore = ! empty($report['restorable_websites']) || ! empty($report['file_restore_websites']);
        if ($restoreMissingFiles && (! $website || ! $hasWebsiteRestore)) {
            throw ValidationException::withMessages(['website' => 'This backup has no recoverable missing website files or folders.']);
        }
        if ((! $restoreMissingFiles && ($websiteFiles || $websiteFileDomain !== null))
            || ($restoreMissingFiles && ($websiteFileDomain !== null
                && (! is_string($websiteFileDomain) || ! isset($report['file_restore_websites'][$websiteFileDomain])
                    || array_diff($websiteFiles, $report['file_restore_websites'][$websiteFileDomain]))))) {
            throw ValidationException::withMessages(['website_files' => 'Choose missing website files from the verified backup.']);
        }
        if ($restoreDomain !== null && $restoreMissingFiles && $websiteFileDomain !== $restoreDomain) {
            throw ValidationException::withMessages(['website_file_domain' => 'Choose files for the domain being copied.']);
        }
        $databases = array_filter($input['databases'] ?? [], fn ($value): bool => $value !== null && $value !== '');
        $databasesAsIs = $input['databases_as_is'] ?? [];
        foreach ($databasesAsIs as $databaseName) {
            if (array_key_exists($databaseName, $databases)) {
                throw ValidationException::withMessages(['databases' => 'Choose either the original database name or a new suffix, not both.']);
            }

            $databases[$databaseName] = substr($databaseName, strlen($review->account->username) + 1);
        }
        $mailboxes = $input['mailboxes'] ?? [];
        if ($restoreDomain !== null && collect($mailboxes)->contains(fn ($address) => ! str_ends_with(strtolower($address), '@'.strtolower($restoreDomain)))) {
            throw ValidationException::withMessages(['mailboxes' => 'Choose mailbox messages belonging to the domain being copied.']);
        }
        $mailDomainScope = $input['mail_domain_scope'] ?? null;
        if ($request->boolean('restore_mail_resources') && $restoreDomain !== null && $mailDomainScope !== $restoreDomain) {
            throw ValidationException::withMessages(['mail_domain_scope' => 'Choose mail resources belonging to the domain being copied.']);
        }
        $restoreDnsDomain = $input['restore_dns_domain'] ?? null;
        if ($restoreCustomDns && $restoreDomain !== null && $restoreDnsDomain !== $restoreDomain) {
            throw ValidationException::withMessages(['restore_dns_domain' => 'Choose DNS records belonging to the domain being copied.']);
        }
        $components = collect($report['components'] ?? [])->keyBy('name');
        foreach ($databases as $name => $suffix) {
            if (! is_string($name) || ! str_starts_with($name, $review->account->username.'_')
                || ! preg_match('/\A[a-z][a-z0-9_]{2,63}\z/', $name) || ! isset($components[$name.'.sql']['sha256'])) {
                throw ValidationException::withMessages(['databases' => 'Choose databases from the verified backup.']);
            }
        }
        foreach ($mailboxes as $address) {
            if (! isset($components['mail-'.$address.'.tar.gz']['sha256'])
                || (! $recreateMissingMailboxes && ! $request->boolean('restore_mail_resources') && ! MailResource::query()->where('kind', 'mailbox')->where('name', $address)
                    ->where('hosting_account_id', $review->hosting_account_id)->where('managed', true)
                    ->where('present', true)->where('status', 'active')->exists())) {
                throw ValidationException::withMessages(['mailboxes' => 'Choose a verified mailbox that is active under the destination account.']);
            }
        }
        if (! $databases && ! $mailboxes && ! $restoreWebsiteDomains && ! $restoreCustomDns && ! $websiteFiles && ! $website
            && ! $request->boolean('restore_access') && ! $request->boolean('restore_mail_resources')) {
            throw ValidationException::withMessages(['components' => 'Select at least one component to restore.']);
        }
        $this->rejectPendingRestore($review->account);

        return DB::transaction(function () use ($review, $report, $databases, $databasesAsIs, $mailboxes, $request, $recreateMissingMailboxes, $websiteDomains, $websiteFiles, $websiteFileDomain, $restoreMissingFiles, $restoreWebsiteDomains, $restoreCustomDns, $restoreDomain, $mailDomainScope, $restoreDnsDomain, $website): RedirectResponse|JsonResponse {
            $source = AccountOperation::query()->whereKey($report['source_backup_id'])->lockForUpdate()->firstOrFail();
            $this->requireAvailableBackup($source);

            return $this->queue($review->account, 'restore_components', [
                'backup_id' => $source->id, 'review_id' => $review->id, 'revision' => $report['source_sha256'],
                'databases' => (object) $databases, 'mailboxes' => $mailboxes, 'website' => $website,
                ...($databasesAsIs ? ['auto_suffix_databases' => $databasesAsIs] : []),
                ...($restoreDomain !== null ? ['restore_domain' => $restoreDomain] : []),
                ...($restoreMissingFiles ? ['restore_missing_files' => true] : []),
                ...($restoreMissingFiles && is_string($websiteFileDomain) ? ['website_file_domain' => $websiteFileDomain] : []),
                ...($restoreCustomDns ? ['restore_custom_dns' => true] : []),
                ...($restoreCustomDns && is_string($restoreDnsDomain) ? ['restore_dns_domain' => $restoreDnsDomain] : []),
                ...($restoreWebsiteDomains ? ['restore_website_domains' => true] : []),
                ...($websiteDomains ? ['website_domains' => $websiteDomains] : []),
                ...($websiteFiles ? ['website_files' => $websiteFiles] : []),
                'restore_access' => $request->boolean('restore_access'),
                'restore_mail_resources' => $request->boolean('restore_mail_resources'),
                ...($request->boolean('restore_mail_resources') && is_string($mailDomainScope) ? ['mail_domain_scope' => $mailDomainScope] : []),
                'replace_credentials' => $request->boolean('replace_credentials'),
                ...($recreateMissingMailboxes ? ['recreate_missing_mailboxes' => true] : []),
            ], 'RESTORE', $request->user()->id);
        });
    }

    public function signOffRestore(Request $request, AccountOperation $accountOperation): RedirectResponse
    {
        $request->validate([
            'application' => ['accepted'], 'mail' => ['accepted'],
            'dns_ssl' => ['accepted'], 'confirmation' => ['required', 'in:VERIFIED'],
        ]);
        DB::transaction(function () use ($accountOperation, $request): void {
            $operation = AccountOperation::query()->lockForUpdate()->findOrFail($accountOperation->id);
            abort_unless($operation->action === 'restore_components' && $operation->status === 'succeeded', 404);
            $payload = $operation->payload;
            if (data_get($payload, 'component_restore.verification.website_runtime') !== 'verified') {
                throw ValidationException::withMessages(['verification' => 'Restore runtime verification must pass before sign-off.']);
            }
            $payload['recovery_signoff'] = ['administrator_id' => $request->user()->id,
                'verified_at' => now()->toIso8601String(), 'application' => true, 'mail' => true, 'dns_ssl' => true];
            $operation->payload = $payload;
            $operation->save();
        });

        return redirect()->route('admin.backup-restore.index', ['review' => data_get($accountOperation->payload, 'changes.review_id')]);
    }

    public function restoreDatabase(Request $request, AccountOperation $review): RedirectResponse|JsonResponse
    {
        $input = $request->validate([
            'confirmation' => ['required', 'in:RESTORE'],
            'source_database' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{2,63}\z/'],
            'suffix' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_]{0,31}\z/'],
        ]);
        abort_unless($review->action === 'restore_review' && $review->status === 'succeeded', 404);
        $report = $review->payload['restore_review'] ?? [];
        $component = collect($report['components'] ?? [])->firstWhere('name', $input['source_database'].'.sql');
        if ($review->account === null || ! is_int($report['source_backup_id'] ?? null)
            || ! is_string($report['source_sha256'] ?? null) || empty($component['sha256'])
            || ! str_starts_with($input['source_database'], $review->account->username.'_')) {
            throw ValidationException::withMessages(['review' => 'Run a new restore review and select a verified database dump.']);
        }

        $this->rejectPendingRestore($review->account);

        return DB::transaction(function () use ($review, $report, $input, $request): RedirectResponse|JsonResponse {
            $source = AccountOperation::query()->whereKey($report['source_backup_id'])->lockForUpdate()->firstOrFail();
            $this->requireAvailableBackup($source);

            return $this->queue($review->account, 'restore_database', [
                'backup_id' => $source->id, 'review_id' => $review->id, 'revision' => $report['source_sha256'],
                'source_database' => $input['source_database'], 'suffix' => $input['suffix'],
            ], 'RESTORE', $request->user()->id);
        });
    }

    public function restoreMailbox(Request $request, AccountOperation $review): RedirectResponse|JsonResponse
    {
        $input = $request->validate([
            'confirmation' => ['required', 'in:RESTORE'],
            'mailbox' => ['required', 'string', 'max:254', 'regex:/\A[a-z0-9][a-z0-9._+\-]*@[a-z0-9][a-z0-9.\-]+\z/'],
        ]);
        abort_unless($review->action === 'restore_review' && $review->status === 'succeeded', 404);
        $report = $review->payload['restore_review'] ?? [];
        $component = collect($report['components'] ?? [])->firstWhere('name', 'mail-'.$input['mailbox'].'.tar.gz');
        if ($review->account === null || ! is_int($report['source_backup_id'] ?? null)
            || ! is_string($report['source_sha256'] ?? null) || empty($component['sha256'])) {
            throw ValidationException::withMessages(['mailbox' => 'Run a new restore review and select a verified mailbox archive.']);
        }
        $this->rejectPendingRestore($review->account);

        return DB::transaction(function () use ($review, $report, $input, $request): RedirectResponse|JsonResponse {
            $source = AccountOperation::query()->whereKey($report['source_backup_id'])->lockForUpdate()->firstOrFail();
            $this->requireAvailableBackup($source);

            return $this->queue($review->account, 'restore_mailbox', [
                'backup_id' => $source->id, 'review_id' => $review->id, 'revision' => $report['source_sha256'],
                'mailbox' => $input['mailbox'],
            ], 'RESTORE', $request->user()->id);
        });
    }

    private function rejectPendingRestore(HostingAccount $account): void
    {
        // Fast non-locking rejection; enqueue still checks under the account lock
        // to prevent races between simultaneous submissions.
        if (AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()) {
            throw ValidationException::withMessages(['account' => 'Another operation is already queued or running for this account. Open View Progress for the existing operation.']);
        }
    }

    private function requireAvailableBackup(AccountOperation $backup): void
    {
        if (data_get($backup->payload, 'backup_deletion.local_deleted') || data_get($backup->payload, 'backup_deletion.pending_operation_id')) {
            throw ValidationException::withMessages(['backup' => 'The local backup was deleted or a deletion is pending. Choose another backup.']);
        }
    }

    public function show(AccountOperation $accountOperation): View
    {
        return view('account-operation', ['operation' => $accountOperation->load('account')]);
    }

    public function resellerQueuedResponse(AccountOperation $operation): JsonResponse
    {
        return response()->json(['operation_id' => $operation->id, 'account_id' => $operation->hosting_account_id], 202)
            ->header('Cache-Control', 'no-store, private');
    }

    private function bulkReseller(BulkAccountSelectionRequest $request, bool $lock = false): ?Reseller
    {
        if (! $request->routeIs('reseller.accounts.bulk', 'reseller.accounts.bulk-preview')) {
            return null;
        }

        $reseller = Reseller::forLogin($request->user(), $lock);
        abort_unless($reseller->allows($request->validated('action') === 'ssl' ? 'ssl' : 'suspend'), 403);

        return $reseller;
    }

    public function bulkPreview(BulkAccountSelectionRequest $request): JsonResponse
    {
        $ids = array_map('intval', $request->validated('ids'));
        sort($ids);
        $reseller = $this->bulkReseller($request);
        $query = $reseller ? $reseller->accounts()->getQuery() : HostingAccount::query();
        $accounts = $query->whereIn('id', $ids)->orderBy('id')->get(['id', 'username', 'status', 'php_version']);
        abort_if($reseller && $accounts->count() !== count($ids), 404);
        $names = $accounts->pluck('username', 'id')->all();
        $version = null;
        $phpReview = [];
        if ($request->validated('action') === 'php-default') {
            $available = WebsitePhpDefault::availableVersions();
            $default = WebsitePhpDefault::version();
            $version = $request->validated('php_version') ?? $default;
            if (! in_array($version, $available, true)) {
                if ($request->validated('php_version') !== null || $available === []) {
                    throw ValidationException::withMessages(['action' => 'The requested website PHP runtime is unavailable.']);
                }
                $version = $available[0];
            }
            $busy = AccountOperation::query()->whereIn('hosting_account_id', $ids)
                ->whereIn('status', ['queued', 'running'])->pluck('hosting_account_id')->flip();
            $phpReview = [
                'php_versions' => $available,
                'php_default' => $default,
                'php_accounts' => $accounts->mapWithKeys(function (HostingAccount $account) use ($version, $busy): array {
                    return [$account->id => [
                        'current' => $account->php_version,
                        'skip' => $this->phpVersionSkipReason($account, $version)
                            ?? ($busy->has($account->id) ? 'An account operation is already pending.' : null),
                    ]];
                })->all(),
            ];
        }
        $token = Crypt::encryptString(json_encode(['ids' => $ids, 'names' => $names, 'php_version' => $version, 'action' => $request->validated('action'), 'delete_scope' => $request->validated('action') === 'delete' ? 'account_owned_resources_v1' : null, 'actor' => $request->user()->id, 'reseller' => $reseller?->id, 'expires' => now()->timestamp + 600], JSON_THROW_ON_ERROR));

        return response()->json(['accounts' => $names, 'php_version' => $version, 'confirmation_token' => $token] + $phpReview)->header('Cache-Control', 'no-store, private');
    }

    public function bulk(BulkAccountOperationRequest $request): JsonResponse
    {
        $reseller = $this->bulkReseller($request);
        $ids = array_map('intval', $request->validated('ids'));
        sort($ids);
        try {
            $confirmed = json_decode(Crypt::decryptString($request->validated('confirmation_token')), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['confirmation_token' => 'The selection could not be verified. Review the selected accounts again.']);
        }
        if (! is_array($confirmed) || ($confirmed['ids'] ?? null) !== $ids || ($confirmed['actor'] ?? null) !== $request->user()->id || ($confirmed['reseller'] ?? null) !== $reseller?->id || ($confirmed['action'] ?? null) !== $request->validated('action') || ! is_array($confirmed['names'] ?? null) || ! is_int($confirmed['expires'] ?? null) || $confirmed['expires'] < now()->timestamp) {
            throw ValidationException::withMessages(['confirmation_token' => 'The account selection changed or expired. Review it again.']);
        }
        if ($request->validated('action') === 'delete' && ($confirmed['delete_scope'] ?? null) !== 'account_owned_resources_v1') {
            throw ValidationException::withMessages(['confirmation_token' => 'The deletion scope changed. Review the backup and owned-resource deletion confirmation again.']);
        }
        $version = null;
        if ($request->validated('action') === 'php-default') {
            $version = $request->validated('php_version') ?? WebsitePhpDefault::version();
            if (($confirmed['php_version'] ?? null) !== $version || ! in_array($version, WebsitePhpDefault::availableVersions(), true)) {
                throw ValidationException::withMessages(['confirmation_token' => 'The reviewed PHP version changed or is unavailable. Review the action again.']);
            }
        }
        $results = [];
        foreach ($ids as $id) {
            $account = ($reseller ? $reseller->accounts()->getQuery() : HostingAccount::query())->find($id);
            if ($account === null || ($confirmed['names'][$id] ?? null) !== $account->username) {
                $results[] = ['id' => $id, 'username' => $confirmed['names'][$id] ?? 'Account #'.$id, 'status' => 'skipped', 'message' => 'Account no longer exists or its identity changed.'];

                continue;
            }
            $action = $request->validated('action');
            if ($action === 'ssl' && $account->ssl_requested && $account->ssl_status === 'issued') {
                $results[] = ['id' => $id, 'username' => $account->username, 'status' => 'skipped', 'message' => 'SSL is already issued.'];

                continue;
            }
            $changes = [];
            if ($action === 'php-default') {
                $changes = ['php_version' => $version];
            }
            if (! $reseller && $action === 'ssl' && ! $account->ssl_requested) {
                $action = 'edit';
                $changes = $account->only(['contact_name', 'contact_email', 'php_version', 'ssh_enabled', 'hosting_package_id', 'reseller_id']);
                $changes['ssl_requested'] = true;
            }
            try {
                $operation = $reseller
                    ? $this->enqueueResellerBulk($request, $account)
                    : $this->enqueue($account, $action, $changes, $action === 'delete' ? $account->username : '', $request->user()->id);
                $results[] = ['id' => $id, 'username' => $account->username, 'status' => 'queued', 'operation_id' => $operation->id, 'progress_url' => $reseller ? route('reseller.accounts.show', ['account' => $id, 'operation' => $operation->id], absolute: false) : route('admin.account-dialog.operation', $operation, absolute: false)];
            } catch (ValidationException $error) {
                $results[] = ['id' => $id, 'username' => $account->username, 'status' => 'skipped', 'message' => collect($error->errors())->flatten()->implode(' ')];
            } catch (\Throwable $error) {
                report($error);
                $results[] = ['id' => $id, 'username' => $account->username, 'status' => 'failed', 'message' => 'The request could not be queued. Inspect account operations before retrying.'];
            }
        }

        return response()->json(['results' => $results], 202)->header('Cache-Control', 'no-store, private');
    }

    private function enqueueResellerBulk(BulkAccountOperationRequest $request, HostingAccount $account): AccountOperation
    {
        return DB::transaction(function () use ($request, $account): AccountOperation {
            $target = HostingAccount::query()->lockForUpdate()->find($account->id);
            $reseller = $this->bulkReseller($request, lock: true);
            if (! $target || $target->reseller_id !== $reseller->id || $target->username !== $account->username) {
                throw ValidationException::withMessages(['ids' => 'The account is no longer assigned to this reseller or its identity changed.']);
            }

            $actor = $request->user()->id;
            $action = $request->validated('action');
            $operation = $action === 'ssl'
                ? $this->enqueueDelegatedSsl($target, $actor)
                : $this->enqueueDelegatedOperation($target, $action, null, $actor);
            $reseller->record($actor, ucfirst($action).' queued for '.$target->username);

            return $operation;
        }, 3);
    }

    private function phpVersionSkipReason(HostingAccount $account, string $version): ?string
    {
        if (! in_array($account->status, ['active', 'ssl_pending'], true)) {
            return 'The account must be active to change PHP.';
        }

        return $account->php_version === $version ? 'Already uses PHP '.$version.'.' : null;
    }

    private function currentEditableSettings(HostingAccount $account): array
    {
        return $account->only([
            'contact_name', 'contact_email', 'php_version', 'php_ini', 'document_root',
            'ssl_requested', 'ssh_enabled', 'hosting_package_id', 'reseller_id',
        ]);
    }

    public function enqueueResellerTransfer(HostingAccount $account, ?int $resellerId, int $administratorId): AccountOperation
    {
        $changes = $this->currentEditableSettings($account);
        $changes['reseller_id'] = $resellerId;

        return $this->enqueue($account, 'edit', $changes, '', $administratorId);
    }

    /** @param array{contact_name: string, contact_email: string} $contact */
    public function enqueueDelegatedContact(HostingAccount $account, array $contact, int $actor): AccountOperation
    {
        return $this->enqueue($account, 'edit', array_replace($this->currentEditableSettings($account), $contact, [
            'reseller_contact' => true,
        ]), '', $actor);
    }

    public function enqueueDelegatedPackage(HostingAccount $account, int $package, int $actor): AccountOperation
    {
        $changes = $this->currentEditableSettings($account);
        $changes['hosting_package_id'] = $package;

        return $this->enqueue($account, 'edit', $changes, '', $actor);
    }

    public function enqueueDelegatedOperation(HostingAccount $account, string $action, #[\SensitiveParameter] ?string $password, int $actor): AccountOperation
    {
        $changes = $action === 'credentials' ? [
            'ssh_enabled' => (bool) $account->ssh_enabled,
            'password_hash' => HostingAccount::linuxPasswordHash($password),
        ] : [];

        return $this->enqueue($account, $action, $changes, '', $actor);
    }

    public function enqueueDelegatedBackup(HostingAccount $account, int $actor): AccountOperation
    {
        return $this->enqueue($account, 'backup', ['reseller_backup' => true], '', $actor);
    }

    public function enqueueDelegatedSsl(HostingAccount $account, int $actor): AccountOperation
    {
        if ($account->ssl_requested) {
            return $this->enqueue($account, 'ssl', [], '', $actor);
        }

        return $this->enqueue($account, 'edit', array_replace($this->currentEditableSettings($account), [
            'ssl_requested' => true,
            'reseller_ssl' => true,
        ]), '', $actor);
    }

    public function enqueueDedicatedIp(HostingAccount $account, ?int $previous, ?int $target, int $actor): AccountOperation
    {
        return $this->enqueue($account, 'dedicated_ip', ['previous' => $previous, 'target' => $target], '', $actor);
    }

    public function enqueueScheduledBackup(HostingAccount $account, int $administratorId): AccountOperation
    {
        return $this->enqueue($account, 'backup', ['scheduled' => true], '', $administratorId);
    }

    /** @param array<string, mixed> $changes */
    public function enqueueApiOperation(HostingAccount $account, string $action, array $changes, string $confirmation, int $administratorId): AccountOperation
    {
        return $this->enqueue($account, $action, $changes, $confirmation, $administratorId);
    }

    /** @param array<string, mixed> $changes */
    private function enqueue(HostingAccount $account, string $action, array $changes, string $confirmation, int $administratorId): AccountOperation
    {
        if ($action === 'delete') {
            $changes = ['delete_scope' => 'account_owned_resources_v1'];
        }

        return DB::transaction(function () use ($account, $action, $changes, $confirmation, $administratorId): AccountOperation {
            $current = HostingAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            if ($action === 'php-default') {
                $reason = $this->phpVersionSkipReason($current, $changes['php_version']);
                if ($reason !== null) {
                    throw ValidationException::withMessages(['account' => $reason]);
                }
                $changes += $this->currentEditableSettings($current);
                $action = 'edit';
            }
            $allowed = match ($action) {
                'dedicated_ip', 'edit', 'delete', 'backup', 'restore_review', 'restore_files', 'restore_database', 'restore_mailbox', 'restore_components', 'fix_permissions', 'ownership_review', 'repair_ownership' => ['active', 'ssl_pending', 'suspended'],
                'credentials', 'suspend', 'ssl' => ['active', 'ssl_pending'],
                'resume' => ['suspended'],
                default => [],
            };
            if (! in_array($current->status, $allowed, true)) {
                throw ValidationException::withMessages(['account' => 'This action is unavailable while the account is pending, provisioning, failed, or in an incompatible state.']);
            }
            if (($action === 'delete' || ($action === 'edit' && $current->reseller_id !== $changes['reseller_id']))
                && Schema::hasTable('dedicated_hosting_ips')
                && DB::table('dedicated_hosting_ips')->where('hosting_account_id', $current->id)->exists()) {
                throw ValidationException::withMessages(['account' => 'Return this account to the shared IP before deleting it or changing its owner.']);
            }
            if (AccountOperation::query()->where('hosting_account_id', $current->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['account' => 'Another operation is already queued or running for this account.']);
            }
            if ($action === 'edit' && $current->ssl_requested && ! $changes['ssl_requested']) {
                throw ValidationException::withMessages(['ssl_requested' => 'SSL cannot be disabled here. Existing certificates are preserved.']);
            }
            if ($action === 'edit' && $current->status === 'suspended' && ($changes['php_version'] !== $current->php_version || $changes['ssl_requested'] !== $current->ssl_requested)) {
                throw ValidationException::withMessages(['account' => 'Reactivate the account before changing PHP or SSL.']);
            }
            if ($action === 'ssl' && ! $current->ssl_requested) {
                throw ValidationException::withMessages(['account' => 'Enable SSL through Edit Account first.']);
            }
            if ($action === 'delete' && $confirmation !== $current->username) {
                throw ValidationException::withMessages(['confirmation' => 'Type the exact Linux username to confirm deletion.']);
            }
            if ($action === 'edit' && ($changes['document_root'] ?? $current->document_root) !== $current->document_root) {
                if ($current->status === 'suspended') {
                    throw ValidationException::withMessages(['document_root' => 'Reactivate the account before changing its document root.']);
                }
                if (DomainOperation::query()->whereIn('hosting_domain_id', HostingDomain::query()->select('id')->where('hosting_account_id', $current->id))->whereIn('status', ['queued', 'running'])->exists()) {
                    throw ValidationException::withMessages(['document_root' => 'Wait for pending domain operations before changing the document root.']);
                }
            }
            if ($action === 'edit') {
                $changes['php_ini'] ??= null;
                if ($current->status === 'suspended' && $changes['php_ini'] !== $current->php_ini) {
                    throw ValidationException::withMessages(['php_ini' => 'Reactivate the account before changing its PHP limits.']);
                }
                if ($changes['hosting_package_id'] !== $current->hosting_package_id) {
                    $package = $changes['hosting_package_id'] === null ? null : HostingPackage::query()->whereKey($changes['hosting_package_id'])->where('is_active', true)->lockForUpdate()->first();
                    if ($changes['hosting_package_id'] !== null && $package === null) {
                        throw ValidationException::withMessages(['hosting_package_id' => 'The selected package is no longer available.']);
                    }
                    $changes['package_snapshot'] = $package?->accountSnapshot();
                    $changes['php_max_children'] = $package?->php_max_children;
                    $changes['request_timeout'] = $package?->request_timeout;
                    $changes['open_files'] = $package?->open_files;
                } else {
                    foreach (['package_snapshot', 'php_max_children', 'request_timeout', 'open_files'] as $key) {
                        $changes[$key] = $current->$key;
                    }
                }
                $changingOwner = $changes['reseller_id'] !== $current->reseller_id;
                if ($changes['reseller_id'] !== null && ($changingOwner || $changes['hosting_package_id'] !== $current->hosting_package_id)) {
                    $reseller = Reseller::query()->whereKey($changes['reseller_id'])->lockForUpdate()->first();
                    if ($reseller === null || ($changingOwner && ! $reseller->is_active)) {
                        throw ValidationException::withMessages(['reseller_id' => 'The selected reseller is no longer available.']);
                    }
                    if ($changingOwner) {
                        $reseller->ensureAccountCapacity($reseller->account_limit);
                        ResellerUsage::checkAdmission($reseller, $current->id);
                    }
                    ResellerUsage::checkAllocations($reseller, $changes['package_snapshot'], $current);
                }
                if ($current->status === 'suspended' && ($changes['hosting_package_id'] !== $current->hosting_package_id || $changes['ssh_enabled'] !== $current->ssh_enabled)) {
                    throw ValidationException::withMessages(['account' => 'Reactivate the account before changing its package or SSH access.']);
                }
            }
            $operation = new AccountOperation;
            $operation->hosting_account_id = $current->id;
            $operation->account_username = $current->username;
            $operation->action = $action;
            $operation->payload = [
                'before' => $current->only(['php_ini', 'id', 'username', 'primary_domain', 'php_version', 'document_root', 'ssl_requested', 'contact_email', 'contact_name', 'status', 'ssh_enabled', 'reseller_id', 'hosting_package_id', 'package_snapshot', 'php_max_children', 'request_timeout', 'open_files']),
                'changes' => $changes,
                'confirmation' => $confirmation,
            ];
            $operation->requested_by = $administratorId;
            $operation->status = 'queued';
            $operation->stage = 'queued';
            $operation->save();
            if ($action === 'edit' && $current->reseller_id !== $changes['reseller_id']) {
                foreach (Reseller::query()->whereKey(array_filter([$current->reseller_id, $changes['reseller_id']]))->get() as $reseller) {
                    $reseller->record($administratorId, 'Ownership transfer queued for '.$current->username.' (operation #'.$operation->id.')');
                }
            }

            return $operation;
        }, 3);

    }

    /** @param array<string, mixed> $changes */
    private function queue(HostingAccount $account, string $action, array $changes, string $confirmation, int $administratorId): RedirectResponse|JsonResponse
    {
        $operation = $this->enqueue($account, $action, $changes, $confirmation, $administratorId);

        if (request()->expectsJson()) {
            return response()->json(['operation_id' => $operation->id, 'account_id' => $account->id, 'status' => 'queued', 'progress_url' => route('admin.account-dialog.operation', $operation, absolute: false), 'details_url' => route('admin.account-operations.show', $operation, absolute: false)], 202)->header('Cache-Control', 'no-store, private');
        }

        return redirect()->route('admin.account-operations.show', $operation);
    }
}
