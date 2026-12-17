<?php

namespace App\Http\Controllers;

use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\Reseller;
use App\Models\User;
use App\ResellerUsage;
use App\Support\ResellerTicketQueue;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResellerPortalController extends Controller
{
    public function index(Request $request): View
    {
        $reseller = Reseller::forLogin($request->user());

        $serverFacts = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true);
        $accountCount = $reseller->accounts()->count();

        return view('reseller-portal', [
            'reseller' => $reseller,
            'accountCount' => $accountCount,
            'usageReport' => ResellerUsage::report($reseller),
            'remaining' => $reseller->account_limit ? max(0, $reseller->account_limit - $reseller->reservedAccountCount()) : null,
            'failedOperationCount' => $this->operations($reseller, $request->user()->id, true)->count(),
            'sslIssues' => $reseller->allows('ssl') ? $this->sslIssues($reseller, $serverFacts['ssl_workspace']['rows'] ?? []) : null,
            'awaitingReplyCount' => $reseller->allows('support') ? ResellerTicketQueue::for($reseller)->count() : null,
        ]);
    }

    public function redirectWorkspace(Request $request, string $section): RedirectResponse
    {
        Reseller::forLogin($request->user());
        $url = $section === 'support'
            ? route('reseller.support.index', absolute: false)
            : route('reseller.workspace.show', $section, absolute: false);
        $query = $request->getQueryString();

        return redirect()->to($url.($query !== null ? '?'.$query : ''), 301);
    }

    private const HISTORY_MODULES = [
        'accounts' => ['account_operations', 'hosting_account_id', 'Accounts & Backups'],
        'domains' => ['domain_operations', 'payload->before->hosting_account_id', 'Domains'],
        'dns' => ['dns_operations', 'payload->reseller_account', 'DNS'],
        'database' => ['sql_operations', 'hosting_account_id', 'Database'],
        'email' => ['mail_operations', 'hosting_account_id', 'Email'],
        'ssl' => ['server_settings_operations', 'payload->reseller_account', 'SSL'],
    ];

    public function workspace(Request $request, string $section, ResellerSslController $ssl): View|JsonResponse
    {
        $reseller = Reseller::forLogin($request->user());
        if (in_array($section, ['domains', 'dns'], true)) {
            return $this->domainsAndDns($request, $reseller, $section);
        }

        if ($section === 'ssl') {
            return $ssl->show($request, $reseller);
        }

        $data = ['reseller' => $reseller];
        $view = $section;
        if ($section === 'ip') {
            $data['accounts'] = $reseller->accounts()->orderBy('username')->paginate(20)->withQueryString();
        }

        if ($section === 'ip') {
            $data['sharedIp'] = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true)['primary_ip'] ?? null;
            $data['dedicatedIps'] = DB::table('dedicated_hosting_ips')->where('reseller_id', $reseller->id)->orderBy('address')->get();
        } elseif ($section === 'operations') {
            $data += $this->operationHistory($request, $reseller);
        }

        return view('reseller-page-'.$view, $data);
    }

    private function domainsAndDns(Request $request, Reseller $reseller, string $section): View
    {
        abort_if($section === 'dns' && ! ($reseller->allows('dns_view') || $reseller->allows('dns_edit')), 403);

        $tab = $section === 'dns' ? 'zones' : 'domains';
        $search = trim($request->string('q')->substr(0, 253)->toString());
        $kind = $request->query('kind');
        $primary = $reseller->accounts()->selectRaw("hosting_accounts.id as id, hosting_accounts.id as account_id, primary_domain as hostname, username, 'primary' as kind, status, ssl_status");
        $additional = DB::table('hosting_domains as domains')
            ->join('hosting_accounts as accounts', 'accounts.id', '=', 'domains.hosting_account_id')
            ->where('accounts.reseller_id', $reseller->id)
            ->select('domains.id', 'accounts.id as account_id', 'domains.name as hostname', 'accounts.username', 'domains.kind', 'domains.status', 'domains.ssl_status');

        if ($tab === 'zones') {
            $primary->whereIn('status', ['active', 'ssl_pending']);
            $additional->whereIn('accounts.status', ['active', 'ssl_pending'])
                ->whereIn('domains.kind', ['addon', 'subdomain'])
                ->whereIn('domains.status', ['active', 'ssl_pending', 'dns_pending']);
        }

        $inventory = DB::query()->fromSub($primary->unionAll($additional), 'reseller_domains');
        if ($tab === 'zones') {
            $inventory->join('dns_zones', 'dns_zones.name', '=', 'reseller_domains.hostname')
                ->where('dns_zones.message', '<>', 'Zone deleted from this server.')
                ->select('reseller_domains.*');
        }

        $direction = $request->query('direction') === 'desc' ? 'desc' : 'asc';
        $size = (int) $request->query('per_page', 20);
        $entries = $inventory
            ->when($tab === 'domains' && in_array($kind, ['primary', 'addon', 'subdomain', 'alias'], true), fn ($query) => $query->where('kind', $kind))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->whereLike('hostname', '%'.$search.'%')->orWhereLike('username', '%'.$search.'%')))
            ->orderBy('hostname', $direction)->orderBy('account_id')
            ->paginate(in_array($size, [10, 20, 50, 100], true) ? $size : 20)->withQueryString();

        return view('reseller-page-dns', compact('reseller', 'section', 'tab', 'search', 'kind', 'direction', 'entries'));
    }

    private function accountOperationRows(string $module, Reseller $reseller): \Illuminate\Database\Query\Builder
    {
        [$table, $account] = self::HISTORY_MODULES[$module];
        $query = DB::table($table.' as operation')
            ->whereIn('operation.'.$account, $reseller->accounts()->select('id'));
        if ($module === 'ssl') {
            $query->whereIn('operation.action', ['ssl_website_renew', 'client_ssl_inventory', 'ssl_generate', 'ssl_preview', 'ssl_install']);
        }

        return $query;
    }

    private function operationHistory(Request $request, Reseller $reseller): array
    {
        $input = $request->validate([
            'module' => ['nullable', Rule::in(array_keys(self::HISTORY_MODULES))],
            'status' => 'nullable|in:queued,running,succeeded,completed,failed,needs_review,resolved',
            'q' => 'nullable|string|max:100',
            'account' => 'nullable|integer|min:1',
            'detail' => 'nullable|string|regex:/\A[a-z]+:[1-9][0-9]{0,17}\z/',
            'per_page' => 'nullable|in:10,20,50',
        ]);
        $failed = $request->boolean('failed_operations');
        $module = $input['module'] ?? null;
        $status = $input['status'] ?? ($failed ? 'failed' : null);
        $search = trim($input['q'] ?? '');
        $queries = [];
        $accounts = $reseller->accounts()->orderBy('username')->pluck('username', 'id');
        abort_if(isset($input['account']) && ! $accounts->has((int) $input['account']), 404);
        $detail = null;
        if (isset($input['detail'])) {
            [$detailModule, $id] = explode(':', $input['detail']);
            abort_unless(isset(self::HISTORY_MODULES[$detailModule]), 404);
            $detail = $this->accountOperationRows($detailModule, $reseller)->where('operation.id', $id)
                ->first(['operation.id', 'operation.action', 'operation.status', 'operation.stage', 'operation.created_at', 'operation.updated_at',
                    'operation.'.self::HISTORY_MODULES[$detailModule][1].' as account_id']);
            abort_unless($detail, 404);
            $detail->module = self::HISTORY_MODULES[$detailModule][2];
            $detail->account = $accounts->get((int) $detail->account_id);
            $detail->note = DB::table('operation_resolutions')->where('module', $detailModule)
                ->where('operation_id', $id)->where('resolved_by', $request->user()->id)->value('note');
        }

        foreach ($module ? [$module] : array_keys(self::HISTORY_MODULES) as $key) {
            $accountColumn = 'operation.'.self::HISTORY_MODULES[$key][1];
            $query = $this->accountOperationRows($key, $reseller)
                ->leftJoin('operation_resolutions as resolution', fn ($join) => $join->on('resolution.operation_id', '=', 'operation.id')->where('resolution.module', $key))
                ->select(['operation.id', 'operation.action', 'operation.status', 'operation.stage', 'operation.created_at', 'operation.updated_at', 'resolution.resolved_at', $accountColumn.' as account_id'])
                ->when(isset($input['account']), fn ($rows) => $rows->whereIn($accountColumn, [(int) $input['account']]))
                ->selectRaw('? as operation_module', [$key]);
            if ($status === 'resolved' || $status === 'needs_review') {
                $query->where('operation.status', 'failed');
                $status === 'resolved' ? $query->whereNotNull('resolution.resolved_at') : $query->whereNull('resolution.resolved_at');
            } elseif ($status !== null) {
                $query->where('operation.status', $status);
            }
            if ($failed) {
                $query->where('operation.created_at', '>=', now()->subDays(7));
            }
            if ($search !== '') {
                $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(function ($matching) use ($pattern, $search): void {
                    $matching->whereRaw("operation.action LIKE ? ESCAPE '!'", [$pattern]);
                    if (ctype_digit(ltrim($search, '#'))) {
                        $matching->orWhere('operation.id', (int) ltrim($search, '#'));
                    }
                });
            }
            $queries[] = $query;
        }
        $query = array_shift($queries);
        foreach ($queries as $other) {
            $query->unionAll($other);
        }

        return [
            'operations' => DB::query()->fromSub($query, 'history')->orderByDesc('updated_at')->orderByDesc('id')->orderBy('operation_module')
                ->paginate((int) ($input['per_page'] ?? 20))->withQueryString(),
            'historyModules' => self::HISTORY_MODULES,
            'historyAccounts' => $accounts,
            'historyDetail' => $detail,
            'historyFilters' => $input,
            'showFailedOperations' => $failed,
        ];
    }

    public function reviewOperations(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'selection' => 'required|array|list|min:1|max:50',
            'selection.*' => 'required|string|distinct|regex:/\A[a-z]+:[1-9][0-9]{0,17}\z/',
            'action' => 'required|in:resolve,reopen',
            'note' => 'nullable|string|max:1000',
        ]);
        sort($input['selection']);
        DB::transaction(function () use ($request, $input): void {
            $reseller = Reseller::forLogin($request->user(), true);
            foreach ($input['selection'] as $selection) {
                [$module, $id] = explode(':', $selection);
                abort_unless(isset(self::HISTORY_MODULES[$module]), 404);
                $operation = $this->accountOperationRows($module, $reseller)->where('operation.id', $id)
                    ->where('operation.status', 'failed')->lockForUpdate()->first(['operation.id']);
                abort_unless($operation, 404);

                if ($input['action'] === 'reopen') {
                    DB::table('operation_resolutions')->where('module', $module)->where('operation_id', $id)
                        ->where('resolved_by', $request->user()->id)->delete();
                } else {
                    DB::table('operation_resolutions')->insertOrIgnore([
                        'module' => $module, 'operation_id' => $id,
                        'resolved_by' => $request->user()->id, 'resolved_at' => now(),
                        'note' => $input['note'] ?? null,
                    ]);
                }
            }
        }, 3);

        return back()->with('status', 'Operation review updated.');
    }

    private function operations(Reseller $reseller, int $actor, bool $failed): Builder
    {
        return AccountOperation::query()->where('requested_by', $actor)
            ->whereIn('hosting_account_id', $reseller->accounts()->select('id'))
            ->when($failed, fn ($query) => $query->where('status', 'failed')->where('created_at', '>=', now()->subDays(7)));
    }

    /** @return array{count: int, examples: Collection} */
    private function sslIssues(Reseller $reseller, array $inventory): array
    {
        $certificateAlerts = collect($inventory)
            ->filter(fn (array $row): bool => in_array($row['status'] ?? null, ['Expired', 'Expiring soon', 'Unavailable'], true))
            ->pluck('id');
        $accountIds = $certificateAlerts->filter(fn ($id): bool => is_string($id) && preg_match('/^account-[1-9][0-9]*$/D', $id))
            ->map(fn (string $id): int => (int) substr($id, 8));
        $siteIds = $certificateAlerts->filter(fn ($id): bool => is_string($id) && preg_match('/^site-[1-9][0-9]*$/D', $id))
            ->map(fn (string $id): int => (int) substr($id, 5));

        $primary = HostingAccount::query()->where('reseller_id', $reseller->id)
            ->whereIn('status', ['active', 'ssl_pending'])->where(function ($query) use ($accountIds): void {
                $query->where(fn ($pending) => $pending->where('ssl_requested', true)->where('ssl_status', '<>', 'issued'))
                    ->orWhereIntegerInRaw('id', $accountIds);
            })->selectRaw('id AS account_id, primary_domain AS hostname');

        $additional = HostingDomain::query()->whereIn('hosting_account_id', $reseller->accounts()->select('id')->whereIn('status', ['active', 'ssl_pending']))
            ->whereIn('kind', ['addon', 'subdomain'])->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])
            ->where(function ($query) use ($siteIds): void {
                $query->where(fn ($pending) => $pending->where('ssl_requested', true)->where('ssl_status', '<>', 'issued'))
                    ->orWhereIntegerInRaw('id', $siteIds)
                    ->orWhere('certificate_expires_at', '<=', now('UTC')->addDays(30));
            })->selectRaw('hosting_account_id AS account_id, name AS hostname');
        $issues = DB::query()->fromSub($primary->unionAll($additional), 'ssl_issues');

        return ['count' => (clone $issues)->count(), 'examples' => $issues->orderBy('hostname')->limit(3)->get()];
    }

    public function changePassword(Request $request): RedirectResponse
    {
        Reseller::forLogin($request->user());
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        if (strlen($data['password']) > 72 || str_contains($data['password'], chr(0))) {
            throw ValidationException::withMessages(['password' => 'Use a password of up to 72 bytes without null characters.']);
        }
        DB::transaction(function () use ($request, $data): void {
            $reseller = Reseller::forLogin($request->user(), true);
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! $user->is_active || $user->is_admin || ! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            $user->password = $data['password'];
            $user->setRememberToken(null);
            $user->save();
            $request->user()->setRawAttributes($user->getAttributes(), true);
            $reseller->record($user->id, 'Reseller changed their panel password');
        }, 3);
        $request->session()->regenerate();

        return to_route('reseller.workspace.show', 'profile')->with('status', 'Password updated.');
    }

    public function operate(Request $request, int $account, AccountOperationController $operations): RedirectResponse|JsonResponse
    {
        Reseller::forLogin($request->user());
        $data = $request->validate([
            'action' => ['required', Rule::in(['credentials', 'suspend', 'resume', 'package'])],
            'hosting_package_id' => ['exclude_unless:action,package', 'required', 'integer', Rule::exists('hosting_packages', 'id')->where('is_active', true)],
            'password' => ['exclude_unless:action,credentials', 'required', 'string', 'min:12', 'max:128', 'confirmed', 'not_regex:/[\x00-\x1F\x7F]/'],
        ]);
        $operation = DB::transaction(function () use ($request, $account, $operations, $data): AccountOperation {
            $target = HostingAccount::query()->whereKey($account)->lockForUpdate()->firstOrFail();
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($target->reseller_id === $reseller->id, 404);
            $privilege = $data['action'] === 'resume' ? 'suspend' : $data['action'];
            abort_unless($reseller->allows($privilege), 403);
            $actor = $request->user()->id;
            if ($privilege === 'package') {
                $package = (int) $data['hosting_package_id'];
                abort_unless(in_array($package, $reseller->approved_packages ?? [], true), 403);
                $operation = $operations->enqueueDelegatedPackage($target, $package, $actor);
            } else {
                $operation = $operations->enqueueDelegatedOperation($target, $data['action'], $data['password'] ?? null, $actor);
            }
            $reseller->record($actor, ucfirst($data['action']).' queued for '.$target->username);

            return $operation;
        }, 3);

        if ($request->expectsJson()) {
            return $operations->resellerQueuedResponse($operation);
        }

        return to_route($data['action'] === 'package' ? 'reseller.accounts.show' : 'reseller.accounts.manage', $account)
            ->with('status', 'Account operation queued.');
    }
}
