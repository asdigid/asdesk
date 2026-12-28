<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingPackage;
use App\WebsitePhpDefault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AsdigServerMigrationController extends Controller
{
    private const ELIGIBLE_STATUSES = ['active', 'ssl_pending', 'suspended'];

    private const JOB_PATTERN = '/\A[a-f0-9]{32}\z/';

    private const INVENTORY_SESSION_KEY = 'asdesk_server_migration.inventory';

    private const MAPPING_SESSION_KEY = 'asdesk_server_migration.package_mappings';

    private const CONNECTION_SESSION_KEY = 'asdesk_server_migration.connection';

    public function redirectLegacy(Request $request): RedirectResponse
    {
        return redirect()->route('admin.asdig-server-migration.index', $request->query(), 301);
    }

    public function index(Request $request, ServerToolsController $worker): Response
    {
        $input = $request->validate(['job' => ['nullable', 'string', 'regex:'.self::JOB_PATTERN]]);
        $job = $input['job'] ?? null;
        $status = $job ? $worker->manageServerMigration($request, ['operation' => 'status', 'job' => $job]) : null;

        $imports = AccountOperation::query()
            ->where('action', 'backup')
            ->whereNotNull('payload->asdig_migration->source_operation_id')
            ->latest('id')
            ->simplePaginate(20)
            ->appends(array_filter(['job' => $job]));

        $accounts = HostingAccount::query()
            ->whereIn('status', self::ELIGIBLE_STATUSES)
            ->orderBy('username')
            ->get(['id', 'username', 'primary_domain', 'php_version']);

        $stagedBackup = null;
        if (($status['state'] ?? null) === 'complete' && ($status['phase'] ?? null) === 'stage') {
            $stagedBackup = AccountOperation::query()
                ->where('action', 'backup')
                ->where('status', 'succeeded')
                ->where('hosting_account_id', $status['report']['destination_account_id'])
                ->where('payload->asdig_migration->sha256', $status['sha256'])
                ->where(fn ($query) => $query->whereNull('payload->backup_deletion->local_deleted')->orWhere('payload->backup_deletion->local_deleted', false))
                ->where(fn ($query) => $query->whereNull('payload->backup_deletion->pending_operation_id')->orWhere('payload->backup_deletion->pending_operation_id', 0))
                ->find($status['report']['destination_backup_id']);
        }

        return response()->view('asdig-server-migration', [
            'accounts' => $accounts,
            'imports' => $imports,
            'migrationPackages' => HostingPackage::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'job' => $job,
            'status' => $status,
            'stagedBackup' => $stagedBackup,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function preflight(Request $request, ServerToolsController $worker): RedirectResponse
    {
        $input = $request->validate([
            'account' => ['required', 'integer', Rule::exists('hosting_accounts', 'id')->whereIn('status', self::ELIGIBLE_STATUSES)],
            'archive' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,247}\.tar\.gz\z/'],
            'sha256' => ['required', 'string', 'regex:/\A[a-fA-F0-9]{64}\z/'],
        ]);

        return $this->queue($request, $worker, [
            'operation' => 'preflight',
            'account' => (int) $input['account'],
            'archive' => $input['archive'],
            'sha256' => strtolower($input['sha256']),
        ]);
    }

    public function stage(Request $request, ServerToolsController $worker): RedirectResponse
    {
        $input = $request->validate([
            'preflight' => ['required', 'string', 'regex:'.self::JOB_PATTERN],
            'confirmation' => ['accepted'],
        ]);

        return $this->queue($request, $worker, ['operation' => 'stage', 'preflight' => $input['preflight']]);
    }

    public function connect(Request $request, ServerToolsController $worker): JsonResponse
    {
        $input = $request->validate([
            'host' => ['required', 'string', 'max:253', 'regex:/\A(?:[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?|\[[0-9A-Fa-f:]+\]|[0-9A-Fa-f:.]+)\z/'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'username' => ['required', 'string', 'regex:/\A[a-z_][a-z0-9_-]{0,31}\z/'],
            'auth_method' => ['required', 'in:key,password'],
            'identity' => ['exclude_unless:auth_method,key', 'required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/'],
            'password' => ['sometimes', 'nullable', 'string', 'min:1', 'max:256', 'not_regex:/[\x00-\x1F\x7F]/'],
            'fingerprint' => ['required', 'string', 'regex:/\ASHA256:[A-Za-z0-9+\/]{43}\z/'],
        ]);
        $result = $worker->manageServerMigration($request, [
            'operation' => 'connect',
            'host' => trim($input['host'], '[]'),
            'port' => (int) $input['port'],
            'username' => $input['username'],
            'auth_method' => $input['auth_method'],
            'identity' => $input['identity'] ?? null,
            'password' => $input['password'] ?? null,
            'fingerprint' => $input['fingerprint'],
        ]);

        if (! ($result['ok'] ?? false)) {
            throw ValidationException::withMessages(['connection' => $result['message'] ?? 'SSH connection failed.']);
        }

        $request->session()->put(self::INVENTORY_SESSION_KEY, [
            'fetched_at' => now()->timestamp,
            'accounts' => $result['accounts'],
        ]);
        $request->session()->put(self::CONNECTION_SESSION_KEY, [
            'host' => trim($input['host'], '[]'),
            'port' => (int) $input['port'],
            'username' => $input['username'],
            'auth_method' => $input['auth_method'],
            'identity' => $input['identity'] ?? null,
            'fingerprint' => $input['fingerprint'],
        ]);
        $request->session()->forget(self::MAPPING_SESSION_KEY);

        return response()->json(['message' => 'SSH connection verified and source account inventory fetched.', 'accounts' => $result['accounts']])
            ->header('Cache-Control', 'no-store, private');
    }

    public function preflightAccounts(Request $request, ServerToolsController $worker): JsonResponse
    {
        $input = $request->validate([
            'accounts' => ['required', 'array', 'min:1', 'max:500'],
            'accounts.*' => ['required', 'string', 'distinct', 'regex:/\A[a-z_][a-z0-9_-]{0,31}\z/'],
        ]);
        $inventory = $request->session()->get(self::INVENTORY_SESSION_KEY);
        if (! is_array($inventory) || ! is_int($inventory['fetched_at'] ?? null) || now()->timestamp - $inventory['fetched_at'] > 1800 || ! is_array($inventory['accounts'] ?? null)) {
            throw ValidationException::withMessages(['accounts' => 'Reconnect to the source and fetch its inventory before running preflight.']);
        }

        $sourceAccounts = collect($inventory['accounts'])->keyBy('username');
        $selectedAccounts = collect($input['accounts'])->map(function (string $username) use ($sourceAccounts): array {
            $account = $sourceAccounts->get($username);
            if (! is_array($account)) {
                throw ValidationException::withMessages(['accounts' => 'One or more selected accounts are not in the current source inventory. Re-fetch the inventory.']);
            }

            return $account;
        });

        $connection = $request->session()->get(self::CONNECTION_SESSION_KEY);
        $retryDestinationIds = is_array($connection)
            ? $this->retryDestinationAccountIds($request, $worker, $connection, $selectedAccounts->all())
            : [];
        $selectedUsernames = $selectedAccounts->pluck('username')->map(fn (string $value): string => mb_strtolower($value));
        $selectedDomains = $selectedAccounts->pluck('domain')->map(fn (string $value): string => mb_strtolower($value));
        $destinationAccounts = HostingAccount::query()
            ->where(function ($query) use ($selectedUsernames, $selectedDomains): void {
                $query->whereIn(DB::raw('LOWER(username)'), $selectedUsernames)->orWhereIn(DB::raw('LOWER(primary_domain)'), $selectedDomains);
            })
            ->get(['id', 'username', 'primary_domain'])
            ->reject(fn (HostingAccount $account): bool => in_array((int) $account->id, array_values($retryDestinationIds), true));
        $destinationUsernames = $destinationAccounts->pluck('username')->map(fn (string $value): string => mb_strtolower($value));
        $destinationDomains = $destinationAccounts->pluck('primary_domain')->map(fn (string $value): string => mb_strtolower($value));
        $availablePackages = HostingPackage::query()->where('is_active', true)->get(['id', 'name']);
        $savedMappings = $request->session()->get(self::MAPPING_SESSION_KEY, []);

        $accountResults = $selectedAccounts->map(function (array $account) use ($destinationUsernames, $destinationDomains, $availablePackages, $savedMappings): array {
            $usernameConflict = $destinationUsernames->contains(mb_strtolower($account['username']));
            $domainConflict = $destinationDomains->contains(mb_strtolower($account['domain']));
            $packageName = trim($account['package']);
            $exactPackage = mb_strtolower($packageName) === 'unassigned'
                ? null
                : $availablePackages->first(fn (HostingPackage $package): bool => mb_strtolower($package->name) === mb_strtolower($packageName));
            $savedPackageId = $savedMappings[$account['username']] ?? null;
            $selectedPackage = $savedPackageId
                ? $availablePackages->firstWhere('id', (int) $savedPackageId)
                : $exactPackage;

            return [
                'username' => $account['username'],
                'domain' => $account['domain'],
                'source_status' => $account['status'],
                'source_package' => $packageName,
                'contact_name' => $account['contact_name'] ?? null,
                'contact_email' => $account['contact_email'] ?? null,
                'php_version' => $account['php_version'] ?? null,
                'destination_conflict' => $usernameConflict || $domainConflict,
                'conflict_detail' => implode(', ', array_filter([
                    $usernameConflict ? 'username already exists' : null,
                    $domainConflict ? 'domain already exists' : null,
                ])),
                'package_mapped' => $selectedPackage !== null,
                'suggested_package_id' => $selectedPackage?->id,
                'suggested_package_name' => $selectedPackage?->name,
            ];
        })->values();

        $conflictCount = $accountResults->where('destination_conflict', true)->count();
        $unmappedCount = $accountResults->where('package_mapped', false)->count();
        $checks = [
            ['key' => 'destination_conflicts', 'label' => 'Destination account conflicts', 'status' => $conflictCount === 0 ? 'passed' : 'blocked', 'detail' => $conflictCount === 0 ? 'No username or primary-domain conflicts found.' : "{$conflictCount} selected account(s) conflict with destination usernames or domains."],
            ['key' => 'package_mapping', 'label' => 'Package and quota mapping', 'status' => $unmappedCount === 0 ? 'passed' : 'needs_review', 'detail' => $unmappedCount === 0 ? 'Every source package matches an active destination package.' : "{$unmappedCount} account(s) have an unassigned or unmatched source package."],
            ['key' => 'capacity', 'label' => 'Disk and account capacity', 'status' => 'not_checked', 'detail' => 'Source account sizes and destination disk capacity are not available in the fetched inventory.'],
            ['key' => 'services', 'label' => 'PHP and service compatibility', 'status' => 'not_checked', 'detail' => 'Source PHP versions and enabled services are not available in the fetched inventory.'],
            ['key' => 'database_mail', 'label' => 'Database and mail readiness', 'status' => 'not_checked', 'detail' => 'Database and mailbox counts are not available in the fetched inventory.'],
            ['key' => 'transfer', 'label' => 'Transfer and checksum readiness', 'status' => 'not_checked', 'detail' => 'No account data has been transferred or checksum-verified yet.'],
        ];

        return response()->json([
            'message' => 'Preflight completed for checks supported by the fetched account inventory. Review pending checks before migration.',
            'summary' => ['selected' => $accountResults->count(), 'conflicts' => $conflictCount, 'unmapped_packages' => $unmappedCount],
            'checks' => $checks,
            'accounts' => $accountResults,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function savePackageMappings(Request $request): JsonResponse
    {
        $input = $request->validate([
            'accounts' => ['required', 'array', 'min:1', 'max:500'],
            'accounts.*' => ['required', 'string', 'distinct', 'regex:/\A[a-z_][a-z0-9_-]{0,31}\z/'],
            'package_mappings' => ['required', 'array'],
            'package_mappings.*' => ['required', 'integer', Rule::exists('hosting_packages', 'id')->where('is_active', true)],
        ]);
        $inventory = $request->session()->get(self::INVENTORY_SESSION_KEY);
        if (! is_array($inventory) || ! is_int($inventory['fetched_at'] ?? null) || now()->timestamp - $inventory['fetched_at'] > 1800 || ! is_array($inventory['accounts'] ?? null)) {
            throw ValidationException::withMessages(['accounts' => 'Reconnect to the source and fetch its inventory before saving package mappings.']);
        }

        $sourceUsernames = collect($inventory['accounts'])->pluck('username')->all();
        $selectedUsernames = $input['accounts'];
        if (array_diff($selectedUsernames, $sourceUsernames) !== [] || array_diff(array_keys($input['package_mappings']), $selectedUsernames) !== [] || array_diff($selectedUsernames, array_keys($input['package_mappings'])) !== []) {
            throw ValidationException::withMessages(['package_mappings' => 'Choose one active destination package for each selected source account.']);
        }

        $request->session()->put(self::MAPPING_SESSION_KEY, $input['package_mappings']);

        return response()->json([
            'message' => 'Destination package mappings saved for the selected accounts.',
            'mapped' => count($input['package_mappings']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function start(Request $request, ServerToolsController $worker): JsonResponse
    {
        $input = $request->validate([
            'accounts' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'accounts.*' => ['required', 'string', 'distinct', 'regex:/\A[a-z][a-z0-9_]{0,15}\z/', Rule::notIn(['root', 'asdesk', 'nginx', 'apache', 'mysql', 'named', 'postfix', 'dovecot', 'vmail', 'mail', 'daemon', 'bin', 'sys', 'sync', 'shutdown', 'halt', 'nobody', 'dbus', 'polkitd', 'rpc', 'sshd', 'chrony', 'systemd', 'ftp', 'operator', 'ntp'])],
            'package_mappings' => ['required', 'array'],
            'package_mappings.*' => ['required', 'integer', Rule::exists('hosting_packages', 'id')->where('is_active', true)],
            'confirmation' => ['required', 'accepted'],
            'auth_method' => ['required', 'in:key,password'],
            'password' => ['exclude_unless:auth_method,password', 'required', 'string', 'min:1', 'max:256', 'not_regex:/[\x00-\x1F\x7F]/'],
        ]);
        $inventory = $request->session()->get(self::INVENTORY_SESSION_KEY);
        $connection = $request->session()->get(self::CONNECTION_SESSION_KEY);
        if (! is_array($inventory) || ! is_int($inventory['fetched_at'] ?? null) || now()->timestamp - $inventory['fetched_at'] > 1800
            || ! is_array($inventory['accounts'] ?? null) || ! is_array($connection)) {
            throw ValidationException::withMessages(['accounts' => 'Reconnect to the source and fetch its inventory before starting migration.']);
        }
        if (($connection['auth_method'] ?? null) !== $input['auth_method']) {
            throw ValidationException::withMessages(['auth_method' => 'The SSH authentication method changed. Reconnect to the source before starting migration.']);
        }
        if (($connection['auth_method'] ?? null) === 'password' && ! is_string($input['password'] ?? null)) {
            throw ValidationException::withMessages(['password' => 'Enter the source SSH password again to start migration.']);
        }
        $selectedUsernames = $input['accounts'];
        if (array_diff($selectedUsernames, array_keys($input['package_mappings'])) !== []
            || array_diff(array_keys($input['package_mappings']), $selectedUsernames) !== []) {
            throw ValidationException::withMessages(['package_mappings' => 'Choose one destination package for each selected account.']);
        }
        $sourceAccounts = collect($inventory['accounts'])->keyBy('username');
        $selectedAccounts = collect($selectedUsernames)->map(function (string $username) use ($sourceAccounts): array {
            $account = $sourceAccounts->get($username);
            if (! is_array($account)) {
                throw ValidationException::withMessages(['accounts' => 'One or more selected accounts are not in the current inventory. Re-fetch the source accounts.']);
            }

            return $account;
        });
        $accountsMissingMetadata = [];
        foreach ($selectedAccounts as $account) {
            $missingFields = [];
            if (! is_string($account['contact_name'] ?? null) || trim($account['contact_name']) === '') {
                $missingFields[] = 'contact name';
            }
            if (! is_string($account['contact_email'] ?? null) || ! filter_var($account['contact_email'], FILTER_VALIDATE_EMAIL)) {
                $missingFields[] = 'valid contact email';
            }
            if (! is_string($account['php_version'] ?? null) || $account['php_version'] === '') {
                $missingFields[] = 'PHP version';
            }
            if ($missingFields !== []) {
                $accountsMissingMetadata[] = $account['username'].': '.implode(', ', $missingFields);
            }
        }
        if ($accountsMissingMetadata !== []) {
            throw ValidationException::withMessages([
                'accounts' => 'Source inventory is missing required fields: '.implode('; ', $accountsMissingMetadata).'. Update those source account details, then reconnect and fetch inventory again.',
            ]);
        }
        $selectedPackages = HostingPackage::query()->where('is_active', true)->whereIn('id', array_values($input['package_mappings']))->get()->keyBy('id');
        $availablePhpVersions = WebsitePhpDefault::availableVersions();
        foreach ($selectedAccounts as $account) {
            $packageId = (int) $input['package_mappings'][$account['username']];
            if (! $selectedPackages->has($packageId)) {
                throw ValidationException::withMessages(['package_mappings' => 'A selected destination package is no longer active. Run preflight again.']);
            }
            if (! in_array($account['php_version'], $availablePhpVersions, true)) {
                throw ValidationException::withMessages(['accounts' => $account['username'].': PHP '.$account['php_version'].' is not available on the destination.']);
            }
            if (! filter_var($account['contact_email'], FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['accounts' => $account['username'].': the source contact email is invalid.']);
            }
        }

        $names = $selectedAccounts->pluck('username');
        $domains = $selectedAccounts->pluck('domain')->map(fn (string $domain): string => mb_strtolower($domain));
        $retryDestinationIds = $this->retryDestinationAccountIds($request, $worker, $connection, $selectedAccounts->all(), $input['package_mappings']);
        $conflicts = HostingAccount::query()->where(function ($query) use ($names, $domains): void {
            $query->whereIn(DB::raw('LOWER(username)'), $names)->orWhereIn(DB::raw('LOWER(primary_domain)'), $domains);
        })->when($retryDestinationIds !== [], fn ($query) => $query->whereNotIn('id', array_values($retryDestinationIds)))->exists();
        if ($conflicts) {
            throw ValidationException::withMessages(['accounts' => 'A destination username or domain now conflicts. Run preflight again before starting migration.']);
        }

        $result = DB::transaction(function () use ($request, $worker, $input, $selectedAccounts, $selectedPackages, $connection, $retryDestinationIds): array {
            $destinationAccounts = [];
            $existingRetryAccounts = $retryDestinationIds === []
                ? collect()
                : HostingAccount::query()->whereIn('id', array_values($retryDestinationIds))->lockForUpdate()->get()->keyBy('username');
            foreach ($selectedAccounts as $sourceAccount) {
                $existingAccount = $existingRetryAccounts->get($sourceAccount['username']);
                if ($existingAccount instanceof HostingAccount) {
                    $destinationAccounts[] = ['username' => $existingAccount->username, 'destination_account_id' => (int) $existingAccount->id];

                    continue;
                }
                $package = $selectedPackages->get((int) $input['package_mappings'][$sourceAccount['username']]);
                $account = new HostingAccount;
                $account->contact_name = trim($sourceAccount['contact_name']);
                $account->contact_email = mb_strtolower(trim($sourceAccount['contact_email']));
                $account->username = $sourceAccount['username'];
                $account->primary_domain = mb_strtolower($sourceAccount['domain']);
                $account->php_version = $sourceAccount['php_version'];
                $account->document_root = '/home/'.$account->username.'/public_html';
                $account->status = HostingAccount::STATUS_PENDING;
                $account->created_by = $request->user()->id;
                $account->pending_password_hash = HostingAccount::linuxPasswordHash(Str::password(48));
                $account->hosting_package_id = $package->id;
                $account->package_snapshot = $package->accountSnapshot();
                $account->php_max_children = $package->php_max_children;
                $account->request_timeout = $package->request_timeout;
                $account->open_files = $package->open_files;
                $account->save();
                $destinationAccounts[] = ['username' => $account->username, 'destination_account_id' => (int) $account->id];
            }

            $job = $worker->manageServerMigration($request, [
                'operation' => 'start',
                ...$connection,
                'password' => $connection['auth_method'] === 'password' ? $input['password'] : null,
                'accounts' => $destinationAccounts,
            ]);
            if (! is_string($job['job'] ?? null) || preg_match(self::JOB_PATTERN, $job['job']) !== 1) {
                throw ValidationException::withMessages(['migration' => $job['message'] ?? 'The migration job could not be queued. No source backup was started.']);
            }

            return ['job' => $job['job'], 'accounts' => $destinationAccounts];
        }, 3);

        return response()->json([
            'message' => 'Migration queued. Destination accounts are provisioning; a fresh full backup will be created for each source account.',
            ...$result,
        ], 202)->header('Cache-Control', 'no-store, private');
    }

    public function migrationStatus(Request $request, ServerToolsController $worker, string $job): JsonResponse
    {
        abort_unless(preg_match(self::JOB_PATTERN, $job) === 1, 404);
        $result = $worker->manageServerMigration($request, ['operation' => 'migration-status', 'job' => $job]);
        if (! is_string($result['state'] ?? null)) {
            throw ValidationException::withMessages(['job' => $result['message'] ?? 'Migration job status is unavailable.']);
        }

        return response()->json(['data' => $result])->header('Cache-Control', 'no-store, private');
    }

    /**
     * @param  array<string, mixed>  $connection
     * @param  list<array<string, mixed>>  $sourceAccounts
     * @param  array<string, int>|null  $packageMappings
     * @return array<string, int>
     */
    private function retryDestinationAccountIds(
        Request $request,
        ServerToolsController $worker,
        array $connection,
        array $sourceAccounts,
        ?array $packageMappings = null,
    ): array {
        $usernames = array_column($sourceAccounts, 'username');
        if ($usernames === []) {
            return [];
        }

        $result = $worker->manageServerMigration($request, [
            'operation' => 'retry-candidates',
            ...$connection,
            'accounts' => $usernames,
        ]);
        if (! ($result['ok'] ?? false) || ! is_array($result['accounts'] ?? null) || count($result['accounts']) !== count($usernames)) {
            return [];
        }

        $candidates = collect($result['accounts'])->keyBy('username');
        if ($candidates->keys()->sort()->values()->all() !== collect($usernames)->sort()->values()->all()) {
            return [];
        }

        $candidateIds = $candidates->pluck('destination_account_id')->all();
        if (count(array_filter($candidateIds, fn (mixed $id): bool => is_int($id) && $id > 0)) !== count($usernames)) {
            return [];
        }

        $destinationAccounts = HostingAccount::query()
            ->whereIn('id', $candidateIds)
            ->get(['id', 'username', 'primary_domain', 'contact_name', 'contact_email', 'php_version', 'document_root', 'status', 'created_by', 'hosting_package_id'])
            ->keyBy('id');
        if ($destinationAccounts->count() !== count($usernames)) {
            return [];
        }

        $retryIds = [];
        foreach ($sourceAccounts as $sourceAccount) {
            $username = $sourceAccount['username'];
            $candidate = $candidates->get($username);
            $destinationAccount = is_array($candidate)
                ? $destinationAccounts->get($candidate['destination_account_id'])
                : null;
            if (! $destinationAccount instanceof HostingAccount
                || ! is_string($destinationAccount->primary_domain)
                || ! is_string($destinationAccount->contact_name)
                || ! is_string($destinationAccount->contact_email)
                || $destinationAccount->username !== $username
                || mb_strtolower($destinationAccount->primary_domain) !== mb_strtolower($sourceAccount['domain'])
                || mb_strtolower($destinationAccount->contact_name) !== mb_strtolower(trim($sourceAccount['contact_name']))
                || mb_strtolower($destinationAccount->contact_email) !== mb_strtolower(trim($sourceAccount['contact_email']))
                || $destinationAccount->php_version !== $sourceAccount['php_version']
                || $destinationAccount->document_root !== '/home/'.$username.'/public_html'
                || $destinationAccount->status !== 'active'
                || (int) $destinationAccount->created_by !== (int) $request->user()->id
                || ($packageMappings !== null && (int) $destinationAccount->hosting_package_id !== (int) $packageMappings[$username])
                || AccountOperation::query()->where('hosting_account_id', $destinationAccount->id)->whereIn('status', ['queued', 'running'])->exists()) {
                return [];
            }

            $retryIds[$username] = (int) $destinationAccount->id;
        }

        return $retryIds;
    }

    /** @param array{operation: string, account?: int, archive?: string, sha256?: string, preflight?: string} $input */
    private function queue(Request $request, ServerToolsController $worker, array $input): RedirectResponse
    {
        $result = $worker->manageServerMigration($request, $input);
        if (! ($result['ok'] ?? false) || ! preg_match(self::JOB_PATTERN, $result['job'] ?? '')) {
            throw ValidationException::withMessages(['migration' => $result['message'] ?? 'The migration worker is unavailable.']);
        }

        return redirect()->route('admin.asdig-server-migration.index', ['job' => $result['job']]);
    }
}
