<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveResellerRequest;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingFeatureSet;
use App\Models\Reseller;
use App\Models\ResellerPackage;
use App\ResellerUsage;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResellerController extends Controller
{
    private const COLUMNS = [
        'name' => 'Reseller', 'contact_email' => 'Email', 'accounts_count' => 'Accounts',
        'account_limit' => 'Account limit', 'disk_quota_mb' => 'Disk quota (MiB)',
        'bandwidth_limit_gb' => 'Monthly bandwidth (GiB)', 'is_active' => 'Status',
    ];

    private function listFilters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'archived'])],
            'sort' => ['nullable', Rule::in(array_keys(self::COLUMNS))],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
    }

    private function listQuery(array $filters): Builder
    {
        $query = Reseller::query()->withCount('accounts');
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $search): Builder => $search->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("contact_email LIKE ? ESCAPE '!'", [$pattern]));
        }
        $status = $filters['status'] ?? null;
        if ($status === 'archived') {
            $query->whereNotNull('archived_at');
        } elseif ($status !== null) {
            $query->whereNull('archived_at')->where('is_active', $status === 'active');
        }
        $sort = $filters['sort'] ?? 'name';
        $direction = $filters['direction'] ?? 'asc';
        if ($sort === 'is_active') {
            $query->orderByRaw('CASE WHEN archived_at IS NOT NULL THEN 1 WHEN is_active = 1 THEN 0 ELSE 2 END '.$direction);
        } else {
            $query->orderBy($sort, $direction);
        }

        return $query->orderBy('id');
    }

    public function index(Request $request): View
    {
        $filters = $this->listFilters($request);

        return view('resellers-index', [
            'resellers' => $this->listQuery($filters)->paginate(20)->withQueryString(),
            'filters' => $filters,
            'columns' => self::COLUMNS,
        ]);
    }

    public function bulk(Request $request): RedirectResponse|JsonResponse
    {
        $input = $request->validate([
            'ids' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'action' => ['required', Rule::in(['activate', 'deactivate'])],
        ]);
        $ids = array_map('intval', $input['ids']);
        $active = $input['action'] === 'activate';
        $actor = $request->user()->id;
        $count = DB::transaction(function () use ($ids, $active, $actor): int {
            $resellers = Reseller::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            if ($resellers->count() !== count($ids)) {
                throw ValidationException::withMessages(['ids' => 'One or more resellers no longer exist. Refresh the list.']);
            }
            $count = 0;
            foreach ($resellers as $reseller) {
                if ($active && $reseller->archived_at !== null) {
                    throw ValidationException::withMessages(['ids' => 'Archived resellers cannot be activated.']);
                }
                if ($reseller->is_active !== $active) {
                    $reseller->update(['is_active' => $active]);
                    $reseller->record($actor, $active ? 'Reseller activated' : 'Reseller deactivated');
                    $count++;
                }
            }

            return $count;
        }, 3);
        $message = $count.' reseller(s) '.($active ? 'activated.' : 'deactivated.');

        return $request->expectsJson() ? response()->json(['message' => $message])
            : redirect()->route('admin.resellers.index')->with('status', $message);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->listFilters($request);
        $options = $request->validate([
            'format' => ['required', Rule::in(['csv', 'excel'])],
            'columns' => ['sometimes', 'array', 'list', 'min:1', 'max:7'],
            'columns.*' => ['required', 'distinct', Rule::in(array_keys(self::COLUMNS))],
        ]);
        $columns = array_intersect_key(self::COLUMNS, array_flip($options['columns'] ?? array_keys(self::COLUMNS)));
        $excel = $options['format'] === 'excel';
        $query = $this->listQuery($filters);

        return response()->streamDownload(function () use ($columns, $excel, $query): void {
            $output = fopen('php://output', 'wb');
            if ($excel) {
                fwrite($output, '<?xml version="1.0" encoding="UTF-8"?>'."\n"
                    .'<?mso-application progid="Excel.Sheet"?>'
                    .'<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Resellers"><Table>');
            } else {
                fwrite($output, "\xEF\xBB\xBF");
            }
            $write = static function (array $values) use ($output, $excel): void {
                if (! $excel) {
                    $safe = array_map(static fn (string $value): string => preg_match('/^[\p{Z}\x00-\x20]*[=+@-]|^[\t\r\n]/u', $value) ? "'".$value : $value, $values);
                    fputcsv($output, $safe, ',', '"', '');

                    return;
                }
                fwrite($output, '<Row>');
                foreach ($values as $value) {
                    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
                    fwrite($output, '<Cell><Data ss:Type="String">'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</Data></Cell>');
                }
                fwrite($output, '</Row>');
            };
            $write(array_values($columns));
            foreach ($query->cursor() as $reseller) {
                $values = [
                    'name' => $reseller->name, 'contact_email' => $reseller->contact_email, 'accounts_count' => (string) $reseller->accounts_count,
                    'account_limit' => $reseller->account_limit ? (string) $reseller->account_limit : 'Unlimited',
                    'disk_quota_mb' => $reseller->disk_quota_mb ? (string) $reseller->disk_quota_mb : 'Unlimited',
                    'bandwidth_limit_gb' => $reseller->bandwidth_limit_gb ? (string) $reseller->bandwidth_limit_gb : 'Unlimited',
                    'is_active' => $reseller->archived_at ? 'Archived' : ($reseller->is_active ? 'Active' : 'Inactive'),
                ];
                $write(array_values(array_intersect_key($values, $columns)));
            }
            if ($excel) {
                fwrite($output, '</Table></Worksheet></Workbook>');
            }
            fclose($output);
        }, $excel ? 'asdig-resellers.xml' : 'asdig-resellers.csv', [
            'Content-Type' => $excel ? 'application/xml; charset=UTF-8' : 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function show(Reseller $reseller): View
    {
        return view('resellers-show', [
            'reseller' => $reseller->load('resellerPackage'),
            'usageReport' => ResellerUsage::report($reseller),
            'accounts' => $reseller->accounts()->orderBy('username')->paginate(20)->withQueryString(),
            'remaining' => $reseller->account_limit ? max(0, $reseller->account_limit - $reseller->reservedAccountCount()) : null,
            'activity' => DB::table('reseller_activity')->leftJoin('users', 'users.id', '=', 'reseller_activity.actor_id')
                ->where('reseller_id', $reseller->id)->orderByDesc('reseller_activity.id')->paginate(15, [
                    'reseller_activity.event', 'reseller_activity.created_at', 'users.name as actor_name',
                ], 'activity_page')->withQueryString(),
            'usage' => $reseller->accounts()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    private const OWNERSHIP_STATUSES = [
        'active' => 'Active', 'ssl_pending' => 'SSL pending', 'suspended' => 'Suspended',
        'pending' => 'Pending provisioning', 'provisioning' => 'Provisioning', 'failed' => 'Provisioning failed',
    ];

    public function ownership(Request $request): View
    {
        $filters = $request->validate([
            'owner' => ['nullable', 'string', 'regex:/\A(?:none|[1-9][0-9]{0,17})\z/'],
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(array_keys(self::OWNERSHIP_STATUSES))],
            'sort' => ['nullable', Rule::in(['username', 'primary_domain', 'reseller', 'status'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $owner = $filters['owner'] ?? '';
        $accounts = HostingAccount::query()->with('reseller')->addSelect([
            'pending_account_operation' => AccountOperation::query()->select('id')
                ->whereColumn('hosting_account_id', 'hosting_accounts.id')
                ->whereIn('status', ['queued', 'running'])->orderBy('id')->limit(1),
        ]);
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $accounts->where(fn (Builder $query) => $query->whereRaw("username LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("primary_domain LIKE ? ESCAPE '!'", [$pattern]));
        }
        if (isset($filters['status'])) {
            $accounts->where('status', $filters['status']);
        }
        $sort = $filters['sort'] ?? 'username';
        $direction = $filters['direction'] ?? 'asc';
        if ($sort === 'reseller') {
            $accounts->orderByRaw('COALESCE((SELECT name FROM resellers WHERE resellers.id = hosting_accounts.reseller_id), ?) '.$direction, ['Administrator']);
        } else {
            $accounts->orderBy($sort, $direction);
        }
        $accounts->orderBy('id');
        if ($owner === 'none') {
            $accounts->whereNull('reseller_id');
        } elseif ($owner !== '') {
            $accounts->where('reseller_id', (int) $owner);
        }

        return view('resellers-ownership', [
            'accounts' => $accounts->paginate(20)->withQueryString(),
            'resellers' => Reseller::query()->orderBy('name')->get(),
            'owner' => $owner,
            'filters' => $filters,
            'statuses' => self::OWNERSHIP_STATUSES,
        ]);
    }

    private function transferSelection(Request $request): array
    {
        $input = $request->validate([
            'accounts' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'accounts.*' => ['required', 'string', 'distinct', 'regex:/\A[1-9][0-9]{0,17}:(?:0|[1-9][0-9]{0,17})\z/'],
            'reseller_id' => ['present', 'nullable', 'integer', Rule::exists('resellers', 'id')->where('is_active', true)],
        ]);
        $target = isset($input['reseller_id']) ? (int) $input['reseller_id'] : null;
        $expectedOwners = [];
        foreach ($input['accounts'] as $selection) {
            [$id, $owner] = array_map('intval', explode(':', $selection));
            if (array_key_exists($id, $expectedOwners)) {
                throw ValidationException::withMessages(['accounts' => 'Select each account once.']);
            }
            $expectedOwners[$id] = $owner;
        }
        ksort($expectedOwners, SORT_NUMERIC);

        return [$expectedOwners, $target];
    }

    public function previewTransfer(Request $request): View
    {
        [$expectedOwners, $target] = $this->transferSelection($request);
        $destination = $target === null ? null : Reseller::query()->where('is_active', true)->findOrFail($target);
        $remaining = $destination?->account_limit ? max(0, $destination->account_limit - $destination->reservedAccountCount()) : null;
        $accounts = HostingAccount::query()->with('reseller')->whereKey(array_keys($expectedOwners))->get()->keyBy('id');
        $busy = AccountOperation::query()->whereIn('hosting_account_id', array_keys($expectedOwners))
            ->whereIn('status', ['queued', 'running'])->pluck('hosting_account_id')->flip();
        $ready = 0;
        $blocked = false;
        $rows = [];
        foreach ($expectedOwners as $id => $owner) {
            $account = $accounts->get($id);
            if (! $account || (int) $account->reseller_id !== $owner) {
                $state = 'Account or ownership changed';
            } elseif ($owner === ($target ?? 0)) {
                $state = 'Already assigned';
            } elseif (! in_array($account->status, ['active', 'ssl_pending', 'suspended'], true) || $busy->has($id)) {
                $state = 'Account is busy or unavailable';
            } else {
                $state = 'Ready';
                $ready++;
            }
            $blocked = $blocked || ! in_array($state, ['Ready', 'Already assigned'], true);
            $rows[] = [
                'username' => $account?->username ?? 'Account #'.$id,
                'domain' => $account?->primary_domain,
                'owner' => $account ? ($account->reseller?->name ?? 'Administrator') : null,
                'selection' => $id.':'.$owner,
                'state' => $state,
            ];
        }

        return view('reseller-transfer-preview', compact('destination', 'remaining', 'rows', 'ready', 'blocked'));
    }

    public function transfer(Request $request, AccountOperationController $operations): RedirectResponse|JsonResponse
    {
        try {
            $request->validate(['confirm' => ['accepted']]);
            [$expectedOwners, $target] = $this->transferSelection($request);

            $queued = DB::transaction(function () use ($expectedOwners, $target, $request, $operations): array {
                $queued = [];
                foreach ($expectedOwners as $id => $owner) {
                    $account = HostingAccount::query()->whereKey($id)->lockForUpdate()->first();
                    if ($account === null || (int) $account->reseller_id !== $owner) {
                        throw ValidationException::withMessages(['accounts' => 'An account or its owner changed. Review the current list and try again.']);
                    }
                    if ($owner === ($target ?? 0)) {
                        continue;
                    }
                    try {
                        $operation = $operations->enqueueResellerTransfer($account, $target, $request->user()->id);
                    } catch (ValidationException $error) {
                        throw ValidationException::withMessages(['accounts' => $account->username.': '.$error->validator->errors()->first()]);
                    }
                    $queued[] = ['id' => $operation->id, 'username' => $account->username];
                }

                return $queued;
            }, 3);
        } catch (ValidationException $error) {
            throw $error->redirectTo(route('admin.resellers.ownership'));
        }

        $message = $queued ? count($queued).' ownership change(s) queued.' : 'The selected accounts already have that owner.';
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'operations' => array_map(static fn (array $operation): array => $operation + [
                    'progress_url' => route('admin.account-dialog.operation', $operation['id'], absolute: false),
                    'details_url' => route('admin.account-operations.show', $operation['id'], absolute: false),
                ], $queued),
            ], $queued ? 202 : 200)->header('Cache-Control', 'no-store, private');
        }

        return redirect()->route('admin.resellers.ownership')
            ->with('status', $message)
            ->with('resellerTransfers', $queued);
    }

    public function create(): View
    {
        $reseller = new Reseller;
        $reseller->is_active = true;

        return view('resellers-form', [
            'reseller' => $reseller,
            'featureSets' => HostingFeatureSet::query()->orderBy('name')->get(['id', 'name']),
            'resellerPackages' => ResellerPackage::query()->orderBy('name')->get(),
            'hostingAccounts' => $this->linkableHostingAccounts($reseller),
        ]);
    }

    public function store(SaveResellerRequest $request): RedirectResponse|JsonResponse
    {
        $input = $request->validated();
        $reseller = DB::transaction(function () use ($input, $request): Reseller {
            $package = null;
            if (isset($input['reseller_package_id'])) {
                $package = ResellerPackage::query()->whereKey($input['reseller_package_id'])->sharedLock()->first();
                if ($package === null) {
                    throw ValidationException::withMessages(['reseller_package_id' => 'The reseller package is no longer available.']);
                }
            }
            $attributes = collect($input)->except(['hosting_account_id', 'reseller_package_id', 'customize_limits', 'login_email'])->all();
            if ($package !== null && ! $request->boolean('customize_limits')) {
                $attributes = array_replace($attributes, $package->limits());
            }
            $reseller = new Reseller($attributes);
            if ($package !== null) {
                $reseller->resellerPackage()->associate($package);
                $reseller->package_limits = $package->limits();
            }
            if (isset($input['hosting_account_id'])) {
                $reseller->hostingAccount()->associate($this->lockLinkableHostingAccount((int) $input['hosting_account_id']));
            }
            if (isset($input['login_email'])) {
                $login = Reseller::linkableLogin($input['login_email']);
                if ($login === null) {
                    throw ValidationException::withMessages(['login_email' => 'Choose an active customer panel login without a reseller workspace.']);
                }
                $reseller->login_user_id = $login->id;
                $reseller->login_enabled = true;
            }
            $reseller->save();
            $reseller->record($request->user()->id, $package ? 'Reseller created with package '.$package->name : 'Reseller created');

            if (isset($login)) {
                $reseller->record($request->user()->id, 'Existing panel login linked to reseller');
            }

            return $reseller;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $reseller->id, 'name' => $reseller->name, 'active' => (bool) $reseller->is_active,
            ], 201);
        }

        return redirect()->route('admin.resellers.edit', $reseller)->with('status', 'Reseller created. You can now assign hosting accounts.');
    }

    public function edit(Reseller $reseller): View
    {
        return view('resellers-form', [
            'reseller' => $reseller->loadCount('accounts'),
            'featureSets' => HostingFeatureSet::query()->orderBy('name')->get(['id', 'name']),
            'hostingAccounts' => $this->linkableHostingAccounts($reseller),
        ]);
    }

    public function update(SaveResellerRequest $request, Reseller $reseller): RedirectResponse|JsonResponse
    {
        $input = $request->validated();
        DB::transaction(function () use ($reseller, $input, $request): void {
            $current = Reseller::query()->whereKey($reseller->id)->lockForUpdate()->firstOrFail();
            if ($current->archived_at !== null && (bool) $input['is_active']) {
                throw ValidationException::withMessages(['is_active' => 'Archived resellers cannot be activated.']);
            }
            if (isset($input['account_limit']) && (int) $input['account_limit'] !== $current->account_limit) {
                $current->ensureAccountCapacity((int) $input['account_limit'], 0);
            }
            if (array_key_exists('hosting_account_id', $input)) {
                $accountId = $input['hosting_account_id'] === null ? null : (int) $input['hosting_account_id'];
                if ($accountId !== $current->hosting_account_id) {
                    $current->hostingAccount()->associate($accountId === null ? null : $this->lockLinkableHostingAccount($accountId));
                }
            }
            $hostingLinkChanged = $current->isDirty('hosting_account_id');
            $current->fill(collect($input)->except('hosting_account_id')->all());
            $oversellingChanged = $current->isDirty('overselling_override');
            $current->save();
            if ($oversellingChanged) {
                $choice = match ($current->overselling_override) {
                    true => 'Enabled',
                    false => 'Disabled',
                    null => 'Use global default',
                };
                $current->record($request->user()->id, 'Overselling setting changed to '.$choice);
            }
            if ($hostingLinkChanged) {
                $current->record($request->user()->id, $current->hosting_account_id === null
                    ? 'Hosting account unlinked'
                    : 'Hosting account linked: '.$current->hostingAccount->username);
            }
            $current->record($request->user()->id, 'Reseller profile updated');
        }, 3);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Reseller updated.']);
        }

        return redirect()->route('admin.resellers.edit', $reseller)->with('status', 'Reseller updated. Existing account assignments are preserved.');
    }

    /** @return Collection<int, HostingAccount> */
    private function linkableHostingAccounts(Reseller $reseller): Collection
    {
        return HostingAccount::query()->where(function (Builder $query) use ($reseller): void {
            $query->whereIn('status', ['active', 'ssl_pending'])
                ->whereNotIn('id', Reseller::query()->whereNotNull('hosting_account_id')->select('hosting_account_id'));

            if ($reseller->hosting_account_id !== null) {
                $query->orWhere('id', $reseller->hosting_account_id);
            }
        })->orderBy('username')->get(['id', 'username', 'primary_domain', 'contact_email']);
    }

    private function lockLinkableHostingAccount(int $accountId): HostingAccount
    {
        $account = HostingAccount::query()->whereKey($accountId)->lockForUpdate()->first();
        if ($account === null || ! in_array($account->status, ['active', 'ssl_pending'], true)
            || Reseller::query()->where('hosting_account_id', $accountId)->lockForUpdate()->first(['id']) !== null) {
            throw ValidationException::withMessages(['hosting_account_id' => 'The hosting account is unavailable or already linked to a reseller.']);
        }

        return $account;
    }
}
