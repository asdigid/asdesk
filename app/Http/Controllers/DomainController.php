<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Http\Requests\FilterDomainsRequest;
use App\Http\Requests\StoreSubdomainRequest;
use App\Models\AccountOperation;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\Reseller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DomainController extends Controller
{
    public function index(FilterDomainsRequest $request): View
    {
        $filters = $request->validated();
        $primary = DB::table('hosting_accounts as a')->selectRaw("a.id, 'primary' AS source, a.id AS account_id, a.primary_domain AS name, a.username AS owner, 'primary' AS kind, a.document_root, a.php_version, 'not_checked' AS dns_status, a.ssl_status, a.status, a.ssl_requested, NULL AS parent_domain");
        $additional = DB::table('hosting_domains as d')->join('hosting_accounts as a', 'a.id', '=', 'd.hosting_account_id')->selectRaw("d.id, 'site' AS source, a.id AS account_id, d.name, a.username AS owner, d.kind, d.document_root, d.php_version, d.dns_status, d.ssl_status, d.status, d.ssl_requested, COALESCE(d.parent_domain, CASE WHEN d.kind='subdomain' THEN a.primary_domain ELSE NULL END) AS parent_domain");
        $query = DB::query()->fromSub($primary->unionAll($additional), 'sites');
        if ($request->filled('q')) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%';
            $query->where(function ($search) use ($pattern): void {
                $search->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("owner LIKE ? ESCAPE '!'", [$pattern]);
            });
        }
        foreach (['account' => 'account_id', 'kind' => 'kind', 'status' => 'status', 'ssl' => 'ssl_status'] as $key => $column) {
            if ($request->filled($key)) {
                $query->where($column, $filters[$key]);
            }
        }
        $query->orderBy($filters['sort'] ?? 'name', $filters['direction'] ?? 'asc')->orderBy('source')->orderBy('id');

        return view('domains-index', ['sites' => $query->paginate((int) ($filters['per_page'] ?? 20))->withQueryString(), 'accounts' => HostingAccount::query()->orderBy('username')->get(['id', 'username']), 'filters' => $filters]);
    }

    public function create(Request $request): View
    {
        $request->validate(['kind' => ['nullable', Rule::in(['addon', 'subdomain', 'alias'])]]);

        $reseller = $request->routeIs('reseller.domains.create') ? Reseller::forLogin($request->user()) : null;
        abort_if($reseller && ! $reseller->allows('create'), 403);
        $accounts = HostingAccount::query()->whereIn('status', ['active', 'ssl_pending'])
            ->when($reseller, fn ($query) => $query->where('reseller_id', $reseller->id))
            ->orderBy('username')->get();
        $accountIds = $accounts->modelKeys();

        return view('domains-create', [
            'accounts' => $accounts,
            'parents' => HostingDomain::query()->whereIn('hosting_account_id', $accountIds)->where('kind', 'addon')
                ->whereIn('status', ['active', 'ssl_pending'])->orderBy('name')->get(),
            'aliasTargets' => HostingDomain::aliasTargets()->whereIn('hosting_account_id', $accountIds)->orderBy('name')->get(),
            'selectedKind' => $request->query('kind', 'addon'),
            'resellerDomainWorkspace' => $reseller !== null,
            'reseller' => $reseller,
        ]);
    }

    public function store(StoreSubdomainRequest $request): RedirectResponse
    {
        $resellerWorkspace = $request->routeIs('reseller.domains.store');
        $domain = DB::transaction(function () use ($request, $resellerWorkspace): HostingDomain {
            $reseller = $resellerWorkspace ? Reseller::forLogin($request->user(), true) : null;
            abort_if($reseller && ! $reseller->allows('create'), 403);
            $account = HostingAccount::query()->when($reseller, fn ($query) => $query->where('reseller_id', $reseller->id))
                ->lockForUpdate()->findOrFail($request->integer('hosting_account_id'));
            if (! in_array($account->status, ['active', 'ssl_pending'], true) || AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['hosting_account_id' => 'Choose an active account without a pending operation.']);
            }
            $domainLimit = (int) ($account->package_snapshot['domains_limit'] ?? 0);
            if ($domainLimit > 0 && HostingDomain::query()->where('hosting_account_id', $account->id)->count() >= $domainLimit) {
                throw ValidationException::withMessages(['hosting_account_id' => 'This account has reached its package limit for additional domains.']);
            }
            $kind = $request->validated('kind');
            $parent = null;
            if ($kind === 'subdomain') {
                $parent = $request->validated('parent_domain') ?: $account->primary_domain;
                if ($parent !== $account->primary_domain) {
                    $parentSite = HostingDomain::query()->where('name', $parent)->where('hosting_account_id', $account->id)->where('kind', 'addon')->whereIn('status', ['active', 'ssl_pending'])->lockForUpdate()->first();
                    if (! $parentSite || DomainOperation::query()->where('hosting_domain_id', $parentSite->id)->whereIn('status', ['queued', 'running'])->exists()) {
                        throw ValidationException::withMessages(['parent_domain' => 'Choose a ready primary or addon domain owned by this account, with no pending operation.']);
                    }
                }
                $name = $request->validated('label').'.'.$parent;
            } else {
                $name = $request->validated('domain_name');
                $registered = HostingAccount::query()->pluck('primary_domain')->merge(HostingDomain::query()->whereIn('kind', ['addon', 'alias'])->pluck('name'));
                foreach ($registered as $known) {
                    if ($name === $known || str_ends_with($name, '.'.$known) || str_ends_with($known, '.'.$name)) {
                        throw ValidationException::withMessages(['domain_name' => 'This domain overlaps a registered primary, addon, or alias domain.']);
                    }
                }
            }
            if ($kind === 'alias') {
                $target = HostingDomain::aliasTarget($account, $request->validated('parent_domain'));
                $parent = $request->validated('parent_domain');
            }
            if (strlen($name) > 253 || HostingAccount::query()->where('primary_domain', $name)->exists() || HostingDomain::query()->where('name', $name)->exists() || in_array($name, ['manage.xkar.web.id', 'medina.xkar.web.id', 'panel.xkar.web.id'], true)) {
                throw ValidationException::withMessages([$kind === 'subdomain' ? 'label' : 'domain_name' => 'This hostname is reserved or already registered.']);
            }
            $site = new HostingDomain;
            $site->hosting_account_id = $account->id;
            $site->name = $name;
            $site->kind = $kind;
            $site->parent_domain = $parent;
            $site->status = 'queued';
            $prefix = $site->scopePath($account);
            $root = $request->validated('document_root') ?: $prefix.'public_html';
            if (! str_starts_with($root, $prefix) || ! preg_match('/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:\/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*\z/', substr($root, strlen($prefix)))) {
                throw ValidationException::withMessages(['document_root' => 'Use a new directory inside '.$prefix.' without dot segments or trailing slashes.']);
            }
            $site->document_root = $kind === 'alias' ? ($target->document_root ?? '/home/'.$account->username.'/public_html') : $root;
            $site->php_version = $account->php_version;
            $site->ssl_requested = $kind === 'alias' || $request->boolean('ssl_requested');
            $site->ssl_status = $site->ssl_requested ? 'pending' : 'not_requested';
            $site->dns_status = 'not_checked';
            $site->stage = 'queued';
            $site->message = 'Waiting for the root worker.';
            $site->created_by = $request->user()->id;
            $site->save();
            WorkerWake::afterCommit('domains');

            return $site;
        });

        return redirect()->route($resellerWorkspace ? 'reseller.domains.show' : 'admin.domains.show', $domain);
    }

    public function show(HostingDomain $hostingDomain): View
    {
        return view('domains-show', ['domain' => $hostingDomain->load('account')]);
    }

    public function resellerShow(Request $request, HostingDomain $hostingDomain): View
    {
        $reseller = Reseller::forLogin($request->user());
        $account = $reseller->accounts()->findOrFail($hostingDomain->hosting_account_id);
        $hostingDomain->setRelation('account', $account);

        return view('domains-show', ['domain' => $hostingDomain, 'resellerDomainWorkspace' => true, 'reseller' => $reseller]);
    }

    public function resellerProgress(Request $request, HostingDomain $hostingDomain): JsonResponse
    {
        Reseller::forLogin($request->user())->accounts()->findOrFail($hostingDomain->hosting_account_id);

        return $this->progress($hostingDomain);
    }

    public function progress(HostingDomain $hostingDomain): JsonResponse
    {
        $body = $hostingDomain->only(['id', 'status', 'stage', 'message', 'dns_status', 'ssl_status', 'attempts', 'ssl_requested', 'kind', 'next_attempt_at']);
        $end = $hostingDomain->getRawOriginal('setup_finished_at') ?: ($hostingDomain->status === 'failed' ? $hostingDomain->getRawOriginal('setup_stopped_at') : null);
        $body['timing'] = ['start' => $hostingDomain->created_at?->getTimestamp(), 'end' => $end ? Carbon::parse($end, 'UTC')->getTimestamp() : null, 'now' => now()->getTimestamp(), 'stages' => json_decode($hostingDomain->getRawOriginal('setup_stage_times') ?? 'null', true)];

        return response()->json($body)->header('Cache-Control', 'no-store, private');
    }
}
