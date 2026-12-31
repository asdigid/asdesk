<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Http\Requests\ClientDomainOperationRequest;
use App\Http\Requests\FilterClientDomainsRequest;
use App\Http\Requests\StoreClientDomainRequest;
use App\Models\AccountOperation;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClientDomainsController extends Controller
{
    private function authorizeClient(Request $request): void
    {
        abort_unless($request->user() && $request->user()->is_active && ! $request->user()->is_admin && $request->user()->clientAccounts()->exists(), 403);
    }

    private function ownedDomain(Request $request, int $id): HostingDomain
    {
        $this->authorizeClient($request);

        return HostingDomain::query()->whereIn('hosting_account_id', $request->user()->clientAccounts()->select('id'))->findOrFail($id);
    }

    private function certificateSnapshot(array $targets): array
    {
        $facts = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true);
        $inventory = $facts['ssl_workspace'] ?? [];
        $source = collect($inventory['rows'] ?? [])->keyBy('id');
        $rows = [];
        foreach ($targets as $target) {
            $key = ($target->source === 'primary' ? 'account-' : 'site-').$target->id;
            $row = $source->get($key);
            if (! is_array($row) || ($row['hostname'] ?? '') !== $target->name || ($row['owner'] ?? '') !== $target->owner) {
                continue;
            }
            $public = array_intersect_key($row, array_flip(['hostname', 'issuer', 'subject', 'notAfter', 'renewal', 'sha256 Fingerprint']));
            $expires = isset($row['notAfter']) ? strtotime($row['notAfter']) : false;
            $seconds = $expires === false ? null : $expires - now()->timestamp;
            $public['remaining_days'] = $seconds === null ? null : (int) ceil($seconds / 86400);
            $public['status'] = $seconds === null ? 'Unavailable' : ($seconds <= 0 ? 'Expired' : ($seconds < 30 * 86400 ? 'Expiring soon' : 'Valid'));
            $rows[$key] = $public;
        }

        return ['rows' => $rows, 'checked_at' => $inventory['checked_at'] ?? null];
    }

    public function index(FilterClientDomainsRequest $request)
    {
        $filters = $request->validated();
        if (($filters['workspace'] ?? 'domains') === 'dns' && in_array($filters['tab'] ?? 'dns', ['dns', 'editor', 'zones'], true)) {
            return app(ClientDnsController::class)->index($request);
        }
        $filters['workspace'] = $filters['workspace'] ?? 'domains';
        $allowedTabs = match ($filters['workspace']) {
            'ssl' => ['autossl', 'custom'],
            'dns' => ['dns', 'editor', 'zones'],
            default => ['all', 'domains', 'subdomains', 'aliases', 'redirects'],
        };
        $filters['tab'] = $filters['tab'] ?? ($filters['workspace'] === 'domains' ? match ($filters['kind'] ?? '') {
            'subdomain' => 'subdomains', 'alias' => 'aliases','addon' => 'domains',default => 'all'
        } : $allowedTabs[0]);
        if (! in_array($filters['tab'], $allowedTabs, true)) {
            throw ValidationException::withMessages(['tab' => 'Choose a tab in the selected workspace.']);
        }
        if ($filters['workspace'] === 'domains') {
            $filters['kind'] = match ($filters['tab']) {
                'domains' => 'addon','subdomains' => 'subdomain', 'aliases' => 'alias',default => ''
            };
        }

        $accounts = $request->user()->clientAccounts()->orderBy('username')->get();
        $allowed = $accounts->pluck('id');
        if (! empty($filters['account'])) {
            abort_unless($allowed->contains((int) $filters['account']), 404);
        }
        $primary = DB::table('hosting_accounts as a')->whereIn('a.id', $allowed)->selectRaw("a.id, 'primary' AS source, a.id AS account_id, a.primary_domain AS name, a.username AS owner, 'primary' AS kind, a.document_root, a.php_version, 'not_checked' AS dns_status, a.ssl_status, a.status, a.ssl_requested, NULL AS parent_domain");
        $additional = DB::table('hosting_domains as d')->join('hosting_accounts as a', 'a.id', '=', 'd.hosting_account_id')->whereIn('a.id', $allowed)->selectRaw("d.id, 'site' AS source, a.id AS account_id, d.name, a.username AS owner, d.kind, d.document_root, d.php_version, d.dns_status, d.ssl_status, d.status, d.ssl_requested, d.parent_domain");
        $query = DB::query()->fromSub($primary->unionAll($additional), 'sites');
        if (! empty($filters['q'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%';
            $query->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("owner LIKE ? ESCAPE '!'", [$pattern]));
        }
        foreach (['account' => 'account_id', 'kind' => 'kind', 'status' => 'status', 'ssl' => 'ssl_status'] as $key => $column) {
            if (! empty($filters[$key])) {
                $query->where($column, $filters[$key]);
            }
        }
        $sites = $query->orderBy($filters['sort'] ?? 'name', $filters['direction'] ?? 'asc')->orderBy('source')->orderBy('id')->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
        $parents = HostingDomain::query()->whereIn('hosting_account_id', $allowed)->where('kind', 'addon')->whereIn('status', ['active', 'ssl_pending'])->get(['hosting_account_id', 'name']);
        $aliasTargets = HostingDomain::aliasTargets()->whereIn('hosting_account_id', $allowed)->orderBy('name')->get();
        $redirectSites = HostingDomain::query()->whereIn('hosting_account_id', $allowed)->whereIn('kind', ['addon', 'subdomain'])->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])->orderBy('name')->get(['id', 'hosting_account_id', 'name']);
        $certificates = $filters['workspace'] === 'ssl' ? $this->certificateSnapshot($sites->items()) : ['rows' => [], 'checked_at' => null];
        $busyDomainIds = DomainOperation::whereIn('hosting_domain_id', $sites->where('source', 'site')->pluck('id'))->whereIn('status', ['queued', 'running'])->pluck('hosting_domain_id')->all();
        $busyAccountIds = AccountOperation::whereIn('hosting_account_id', $allowed)->whereIn('status', ['queued', 'running'])->pluck('hosting_account_id')->all();
        $data = compact('busyDomainIds', 'busyAccountIds', 'filters', 'accounts', 'sites', 'parents', 'aliasTargets', 'redirectSites', 'certificates') + ['canOpenReseller' => $request->user()->canAccessWorkspace('reseller')];
        if ($request->expectsJson()) {
            return response()->json(['html' => view('client-domains-content', $data)->render()])->header('Cache-Control', 'no-store, private');
        }

        return response()->view('client-domains', $data)->header('Cache-Control', 'no-store, private');
    }

    public function detail(Request $request, string $kind, int $id): JsonResponse
    {
        if ($request->has('redirect_operation')) {
            return app(ClientDomainRedirectController::class)->progress($request, $kind, $id);
        }
        $this->authorizeClient($request);
        if ($kind === 'primary') {
            $account = $request->user()->clientAccounts()->findOrFail($id);
            $domain = null;
        } else {
            abort_unless($kind === 'site', 404);
            $domain = $this->ownedDomain($request, $id);
            $account = $request->user()->clientAccounts()->findOrFail($domain->hosting_account_id);
        }
        $busy = AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()
            || ($domain && DomainOperation::query()->where('hosting_domain_id', $domain->id)->whereIn('status', ['queued', 'running'])->exists());
        $pendingOperation = $domain ? DomainOperation::query()->where('hosting_domain_id', $domain->id)->whereIn('status', ['queued', 'running'])->latest('id')->first(['id']) : null;

        $certificate = null;
        $certificateCheckedAt = null;
        if ($request->boolean('ssl_details')) {
            $target = (object) ['source' => $domain ? 'site' : 'primary', 'id' => $domain?->id ?? $account->id, 'name' => $domain?->name ?? $account->primary_domain, 'owner' => $account->username];
            $snapshot = $this->certificateSnapshot([$target]);
            $certificate = $snapshot['rows'][($domain ? 'site-' : 'account-').$target->id] ?? null;
            $certificateCheckedAt = $snapshot['checked_at'];
        }
        $view = $request->boolean('ssl_details') ? 'client-ssl-detail' : 'client-domain-detail';

        return response()->json(['html' => view($view, compact('account', 'domain', 'busy', 'pendingOperation', 'certificate', 'certificateCheckedAt'))->render()])->header('Cache-Control', 'no-store, private');
    }

    public function store(StoreClientDomainRequest $request): JsonResponse
    {
        $domain = DB::transaction(function () use ($request): HostingDomain {
            $account = $request->user()->clientAccounts()->lockForUpdate()->findOrFail($request->integer('hosting_account_id'));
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
            $prefix = '/home/'.$account->username.'/';
            $root = $request->validated('document_root') ?: $site->scopePath($account).'public_html';
            if (($root === $prefix.'domains' || preg_match('~^'.preg_quote($prefix, '~').'(?:mail|maildir)(?:/|$)~i', $root)) || ! str_starts_with($root, $prefix) || ! preg_match('/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:\/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*\z/', substr($root, strlen($prefix)))) {
                throw ValidationException::withMessages(['document_root' => 'Use an account-owned directory inside '.$prefix.' without dot segments or trailing slashes.']);
            }
            $site->document_root = $kind === 'alias' ? $target->document_root : $root;
            $site->php_version = $account->php_version;
            $site->ssl_requested = $kind === 'alias' || $request->boolean('ssl_requested');
            $site->ssl_status = $site->ssl_requested ? 'pending' : 'not_requested';
            $site->dns_status = 'not_checked';
            $site->stage = 'queued';
            $site->message = 'Waiting for the root worker.';
            $site->created_by = $request->user()->id;
            $site->save();

            return $site;
        });

        return response()->json(['progress_url' => route('client.domains.setup', $domain, absolute: false), 'name' => $domain->name], 202)->header('Cache-Control', 'no-store, private');
    }

    private function queue(int $id, string $action, array $changes, string $confirmation, int $actor): DomainOperation
    {
        return DB::transaction(function () use ($id, $action, $changes, $confirmation, $actor): DomainOperation {
            $reference = HostingDomain::query()->findOrFail($id);
            $account = request()->user()->clientAccounts()->lockForUpdate()->findOrFail($reference->hosting_account_id);
            $domain = HostingDomain::query()->lockForUpdate()->findOrFail($id);
            if ($domain->hosting_account_id !== $account->id || ! in_array($domain->kind, ['addon', 'subdomain', 'alias'], true) || ! in_array($domain->status, ['active', 'ssl_pending', 'dns_pending'], true) || ! in_array($account->status, ['active', 'ssl_pending'], true)) {
                throw ValidationException::withMessages(['action' => 'Only ready ASDesk-managed domains on active accounts can be changed.']);
            }
            if (DomainOperation::query()->where('hosting_domain_id', $id)->whereIn('status', ['queued', 'running'])->exists() || AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another operation is queued or running for this domain or its account.']);
            }
            if ($action === 'ssl' && $domain->ssl_status === 'issued') {
                throw ValidationException::withMessages(['action' => 'SSL is already issued for this domain.']);
            }
            if ($domain->kind === 'alias' && ($action === 'edit_root' || ($changes['delete_scope'] ?? '') === 'website_files_backup_v4')) {
                throw ValidationException::withMessages(['action' => 'An alias shares its target website. Only the alias can be removed.']);
            }
            if ($action === 'edit_root') {
                $prefix = '/home/'.$account->username.'/';
                $root = $changes['document_root'];
                if (($root === $prefix.'domains' || preg_match('~^'.preg_quote($prefix, '~').'(?:mail|maildir)(?:/|$)~i', $root)) || ! str_starts_with($root, $prefix) || ! preg_match('/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:\/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*\z/', substr($root, strlen($prefix)))) {
                    throw ValidationException::withMessages(['document_root' => 'Use an existing directory inside '.$prefix.' with no dot segments.']);
                }
            }
            if ($action === 'delete' && HostingDomain::query()->where('hosting_account_id', $account->id)->where('parent_domain', $domain->name)->exists()) {
                throw ValidationException::withMessages(['action' => 'Remove this website’s subdomains and aliases first.']);
            }
            if ($action === 'delete' && $confirmation !== $domain->name) {
                throw ValidationException::withMessages(['confirmation' => 'Enter the exact domain name to confirm deletion.']);
            }
            if ($action === 'delete') {
                $changes = ['delete_scope' => $changes['delete_scope'] ?? 'website_cascade_mail_v3', ...(($changes['delete_scope'] ?? '') === 'website_files_backup_v4' ? ['files_confirmation' => $changes['files_confirmation'] ?? ''] : [])];
            }
            $before = $domain->only(['id', 'hosting_account_id', 'name', 'kind', 'document_root', 'php_version', 'ssl_requested', 'parent_domain']);

            WorkerWake::afterCommit('domains');

            return DomainOperation::query()->create(['hosting_domain_id' => $id, 'domain_name' => $domain->name, 'action' => $action, 'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the root worker.', 'requested_by' => $actor, 'payload' => ['before' => $before, 'changes' => $changes, 'confirmation' => $confirmation]]);
        });
    }

    public function operate(ClientDomainOperationRequest $request, int $id): JsonResponse
    {
        if (in_array($request->input('action'), ['redirect_read', 'redirect_save'], true)) {
            return app(ClientDomainRedirectController::class)->store($request, $id);
        }
        if ($request->has('ids')) {
            return $this->bulkOperate($request, $id);
        }
        $domain = $this->ownedDomain($request, $id);
        $action = $request->validated('action');
        if ($action === 'delete' && ($request->validated('confirmation') !== 'DELETE' || ! $request->boolean('acknowledge'))) {
            throw ValidationException::withMessages(['confirmation' => 'Acknowledge the deletion scope and type DELETE.']);
        }
        $changes = $action === 'edit_root' ? ['document_root' => $request->validated('document_root')] : ($action === 'delete' ? $request->safe()->only(['delete_scope', 'files_confirmation']) : []);
        $operation = $this->queue($domain->id, $action, $changes, $action === 'delete' ? $domain->name : '', $request->user()->id);

        return response()->json(['progress_url' => route('client.domains.operation-progress', $operation->id, absolute: false), 'name' => $domain->name], 202)->header('Cache-Control', 'no-store, private');
    }

    private function bulkOperate(ClientDomainOperationRequest $request, int $id): JsonResponse
    {
        $this->authorizeClient($request);
        $action = $request->validated('action');
        $ids = array_map('intval', $request->validated('ids'));
        sort($ids);
        if (! in_array($action, ['ssl', 'delete'], true) || ! in_array($id, $ids, true)) {
            throw ValidationException::withMessages(['ids' => 'Choose managed domains and either Retry SSL or Delete domains.']);
        }
        if ($action === 'delete' && ($request->validated('confirmation') !== 'DELETE' || ! $request->boolean('acknowledge'))) {
            throw ValidationException::withMessages(['confirmation' => 'Acknowledge the deletion scope and type DELETE.']);
        }
        $operations = DB::transaction(function () use ($request, $ids, $action): array {
            $domains = [];
            $completed = [];
            foreach ($ids as $domainId) {
                $domain = HostingDomain::query()->whereIn('hosting_account_id', $request->user()->clientAccounts()->select('id'))->find($domainId);
                if ($domain) {
                    $domains[] = $domain;

                    continue;
                }
                $operation = $action === 'delete' ? DomainOperation::query()
                    ->where('requested_by', $request->user()->id)
                    ->where('action', 'delete')->whereIn('status', ['running', 'succeeded'])
                    ->where('payload->before->id', $domainId)->latest('id')->first() : null;
                abort_unless($operation && $request->user()->clientAccounts()->whereKey((int) data_get($operation->payload, 'before.hosting_account_id'))->exists(), 404);
                $completed[] = ['name' => $operation->domain_name, 'progress_url' => route('client.domains.operation-progress', $operation->id, absolute: false)];
            }
            if ($completed !== []) {
                if ($domains !== []) {
                    throw ValidationException::withMessages(['ids' => 'Some selected domains have already been deleted. Refresh the domain list before retrying the remaining selection. No new operations were queued.']);
                }

                return $completed;
            }
            $accountIds = array_unique(array_map(fn (HostingDomain $domain): int => $domain->hosting_account_id, $domains));
            sort($accountIds);
            foreach ($accountIds as $accountId) {
                $request->user()->clientAccounts()->lockForUpdate()->findOrFail($accountId);
            }
            $renewals = $action === 'ssl' ? array_filter($domains, fn (HostingDomain $domain): bool => $domain->ssl_status === 'issued') : [];
            if ($renewals !== []) {
                DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
                if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                    throw ValidationException::withMessages(['action' => 'Another server operation is pending. Retry after it finishes.']);
                }
            }
            $operations = [];
            foreach ($domains as $domain) {
                $domain = HostingDomain::query()->lockForUpdate()->findOrFail($domain->id);
                if ($renewals !== [] && $domain->ssl_status === 'issued') {
                    $operations[] = $this->queueCertificateRenewal($request, $domain);

                    continue;
                }

                $operation = $this->queue($domain->id, $action, $action === 'delete' ? $request->safe()->only(['delete_scope', 'files_confirmation']) : [], $action === 'delete' ? $domain->name : '', $request->user()->id);
                $operations[] = ['name' => $domain->name, 'progress_url' => route('client.domains.operation-progress', $operation->id, absolute: false)];
            }

            return $operations;
        });

        return response()->json(['operations' => $operations], 202)->header('Cache-Control', 'no-store, private');
    }

    /** @return array{name: string, progress_url: string} */
    private function queueCertificateRenewal(ClientDomainOperationRequest $request, HostingDomain $domain): array
    {
        $account = $request->user()->clientAccounts()->findOrFail($domain->hosting_account_id);
        $target = 'site-'.$domain->id;
        $snapshot = $this->certificateSnapshot([(object) [
            'source' => 'site',
            'id' => $domain->id,
            'name' => $domain->name,
            'owner' => $account->username,
        ]]);
        if (! in_array($domain->kind, ['addon', 'subdomain'], true)
            || $domain->status !== 'active'
            || ! in_array($account->status, ['active', 'ssl_pending'], true)
            || ($snapshot['rows'][$target]['renewal'] ?? null) !== 'Certbot') {
            throw ValidationException::withMessages(['action' => 'Only active add-on domains and subdomains with managed Certbot certificates can be renewed.']);
        }
        if (DomainOperation::query()->where('hosting_domain_id', $domain->id)->whereIn('status', ['queued', 'running'])->exists()
            || AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()) {
            throw ValidationException::withMessages(['action' => 'Another operation is queued or running for this domain or its account.']);
        }

        $operation = DB::table('server_settings_operations')->insertGetId([
            'action' => 'ssl_website_renew',
            'requested_by' => $request->user()->id,
            'payload' => json_encode(['target' => $target, 'client_account' => $account->id, 'client_hostname' => $domain->name], JSON_THROW_ON_ERROR),
            'status' => 'queued',
            'stage' => 'queued',
            'message' => 'Waiting for the certificate worker.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        WorkerWake::afterCommit('server-settings');

        return ['name' => $domain->name, 'progress_url' => route('client.domains.operation-progress', ['id' => $operation, 'type' => 'ssl-renewal'], absolute: false)];
    }

    public function setup(Request $request, int $id): JsonResponse
    {
        $domain = $this->ownedDomain($request, $id);
        $ready = in_array($domain->status, ['active', 'ssl_pending', 'dns_pending'], true);

        return response()->json(['name' => $domain->name, 'status' => $domain->status, 'stage' => $domain->stage, 'done' => $ready || $domain->status === 'failed', 'failed' => $domain->status === 'failed', 'attention' => in_array($domain->status, ['ssl_pending', 'dns_pending'], true), 'message' => $domain->status === 'failed' ? 'Setup stopped. Contact your administrator to review the private journal.' : ($domain->kind === 'alias' ? $domain->message : ($ready ? 'Website setup finished. Review DNS and SSL status.' : 'Website setup is in progress.'))])->header('Cache-Control', 'no-store, private');
    }

    public function operationProgress(Request $request, int $id): JsonResponse
    {
        if ($request->query('type') === 'ssl-renewal') {
            return app(ClientSslInventoryController::class)->progress($request, $id, renewalOnly: true);
        }

        $this->authorizeClient($request);
        $operation = DomainOperation::query()->findOrFail($id);
        $owner = data_get($operation->payload, 'before.hosting_account_id');
        abort_unless($owner && $request->user()->clientAccounts()->whereKey($owner)->exists(), 404);
        $failed = $operation->status === 'failed';
        $done = in_array($operation->status, ['succeeded', 'failed'], true);

        return response()->json(['name' => $operation->domain_name, 'status' => $operation->status, 'stage' => $operation->stage, 'done' => $done, 'failed' => $failed, 'message' => $failed ? 'Operation stopped. Contact your administrator to review the private journal.' : ($done ? 'Operation completed. The domain list is updating with the latest status.' : 'Your domain operation is in progress.')])->header('Cache-Control', 'no-store, private');
    }
}
