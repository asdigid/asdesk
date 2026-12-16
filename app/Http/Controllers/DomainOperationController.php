<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Http\Requests\DomainBulkRequest;
use App\Http\Requests\StoreDomainOperationRequest;
use App\Models\AccountOperation;
use App\Models\DomainOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DomainOperationController extends Controller
{
    public function dialog(Request $request, string $kind, int $id): Response
    {
        $reseller = $request->routeIs('reseller.domains.dialog') ? Reseller::forLogin($request->user()) : null;
        $accounts = HostingAccount::query()->when($reseller, fn ($query) => $query->where('reseller_id', $reseller->id));
        $domain = null;
        if ($kind === 'primary') {
            $account = $accounts->findOrFail($id);
        } else {
            abort_unless($kind === 'site', 404);
            $domain = HostingDomain::query()->whereIn('hosting_account_id', $accounts->select('id'))->findOrFail($id);
            $account = $domain->account;
        }

        $busy = AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()
            || ($domain && DomainOperation::query()->where('hosting_domain_id', $domain->id)->whereIn('status', ['queued', 'running'])->exists());

        return response()->view('domain-dialog', compact('account', 'domain', 'busy', 'reseller'))->header('Cache-Control', 'no-store, private');
    }

    private function queue(int $id, string $action, array $changes, string $confirmation, int $actor, ?User $resellerLogin = null): DomainOperation
    {
        return DB::transaction(function () use ($id, $action, $changes, $confirmation, $actor, $resellerLogin): DomainOperation {
            $reference = HostingDomain::query()->findOrFail($id);
            $account = HostingAccount::query()->lockForUpdate()->findOrFail($reference->hosting_account_id);
            if ($resellerLogin) {
                $reseller = Reseller::forLogin($resellerLogin, true);
                abort_unless($account->reseller_id === $reseller->id, 404);
                abort_unless($reseller->allows('create'), 403);
            }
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
            if ($domain->kind === 'alias' && ($action === 'edit_root' || in_array($changes['delete_scope'] ?? '', ['website_files_backup_v3', 'website_keep_files_remove_empty_mail_v1'], true))) {
                throw ValidationException::withMessages(['action' => 'An alias shares its target website. Only the alias can be removed.']);
            }
            if ($action === 'edit_root') {
                $prefix = '/home/'.$account->username.'/';
                $root = $changes['document_root'];
                if ($root === $prefix.'domains'
                    || preg_match('~^'.preg_quote($prefix, '~').'(?:mail|maildir)(?:/|$)~i', $root)
                    || ! str_starts_with($root, $prefix) || ! preg_match('/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:\/[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)*\z/', substr($root, strlen($prefix)))) {
                    throw ValidationException::withMessages(['document_root' => 'Use an account-owned directory inside '.$prefix.' with no dot segments.']);
                }
            }
            if ($action === 'delete' && HostingDomain::query()->where('hosting_account_id', $account->id)->where('parent_domain', $domain->name)->exists()) {
                throw ValidationException::withMessages(['action' => 'Remove this website’s subdomains and aliases first.']);
            }
            if ($action === 'delete' && $confirmation !== $domain->name) {
                throw ValidationException::withMessages(['confirmation' => 'Enter the exact domain name to confirm deletion.']);
            }
            if ($action === 'delete') {
                $changes = ['delete_scope' => $changes['delete_scope'] ?? 'website_keep_files_v2', ...(($changes['delete_scope'] ?? '') === 'website_files_backup_v3' ? ['files_confirmation' => $changes['files_confirmation'] ?? ''] : [])];
            }
            $before = $domain->only(['id', 'hosting_account_id', 'name', 'kind', 'document_root', 'php_version', 'ssl_requested', 'parent_domain']);

            $operation = DomainOperation::query()->create(['hosting_domain_id' => $id, 'domain_name' => $domain->name, 'action' => $action, 'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the root worker.', 'requested_by' => $actor, 'payload' => ['before' => $before, 'changes' => $changes, 'confirmation' => $confirmation]]);
            WorkerWake::afterCommit('domains');

            return $operation;
        });
    }

    public function store(StoreDomainOperationRequest $request, HostingDomain $hostingDomain): JsonResponse
    {
        if ($request->validated('action') === 'delete' && $request->validated('confirmation') !== 'DELETE') {
            throw ValidationException::withMessages(['confirmation' => 'Type DELETE to confirm deletion.']);
        }
        if ($request->validated('action') === 'delete' && ! $request->boolean('acknowledge')) {
            throw ValidationException::withMessages(['acknowledge' => 'Acknowledge the deletion scope.']);
        }
        $changes = $request->validated('action') === 'edit_root' ? ['document_root' => $request->validated('document_root')] : ($request->validated('action') === 'delete' ? $request->safe()->only(['delete_scope', 'files_confirmation']) : []);
        $resellerWorkspace = $request->routeIs('reseller.domains.operations');
        $operation = $this->queue(
            $hostingDomain->id,
            $request->validated('action'),
            $changes,
            $request->validated('action') === 'delete' ? $hostingDomain->name : '',
            $request->user()->id,
            $resellerWorkspace ? $request->user() : null,
        );
        $progressRoute = $resellerWorkspace ? 'reseller.domain-operations.progress' : 'admin.domain-operations.progress';

        return response()->json(['operation_id' => $operation->id, 'progress_url' => route($progressRoute, $operation, absolute: false), 'status' => 'queued'], 202);
    }

    public function progress(DomainOperation $domainOperation): JsonResponse
    {
        return response()->json($domainOperation->only(['id', 'domain_name', 'action', 'status', 'stage', 'message']))->header('Cache-Control', 'no-store, private');
    }

    public function show(DomainOperation $domainOperation): View
    {
        return view('domain-operation', ['operation' => $domainOperation]);
    }

    public function preview(DomainBulkRequest $request): JsonResponse
    {
        $ids = array_map('intval', $request->validated('ids'));
        sort($ids);
        $names = HostingDomain::query()->whereIn('id', $ids)->orderBy('id')->pluck('name', 'id')->all();
        $token = Crypt::encryptString(json_encode(['actor' => $request->user()->id, 'ids' => $ids, 'names' => $names, 'action' => $request->validated('action'), 'delete_scope' => $request->validated('delete_scope'), 'expires' => now()->addMinutes(10)->timestamp], JSON_THROW_ON_ERROR));

        return response()->json(['names' => $names, 'confirmation_token' => $token]);
    }

    public function bulk(DomainBulkRequest $request): JsonResponse
    {
        try {
            $selection = json_decode(Crypt::decryptString((string) $request->input('confirmation_token')), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['confirmation_token' => 'Review the selection again.']);
        }
        $ids = array_map('intval', $request->validated('ids'));
        sort($ids);
        $names = HostingDomain::query()->whereIn('id', $ids)->orderBy('id')->pluck('name', 'id')->all();
        if (($selection['actor'] ?? null) !== $request->user()->id || ($selection['ids'] ?? null) !== $ids || ($selection['names'] ?? null) !== $names || ($selection['action'] ?? null) !== $request->validated('action') || ($selection['delete_scope'] ?? null) !== $request->validated('delete_scope') || ($selection['expires'] ?? 0) < now()->timestamp) {
            throw ValidationException::withMessages(['confirmation_token' => 'Selection changed or expired. Review it again.']);
        }
        if ($request->validated('action') === 'delete' && ($request->input('confirmation') !== 'DELETE' || ! $request->boolean('acknowledge'))) {
            throw ValidationException::withMessages(['confirmation' => 'Acknowledge the scope and type DELETE.']);
        }
        $results = [];
        foreach ($ids as $id) {
            try {
                $operation = $this->queue($id, $request->validated('action'), $request->validated('action') === 'delete' ? $request->safe()->only(['delete_scope', 'files_confirmation']) : [], $request->validated('action') === 'delete' ? ($names[$id] ?? '') : '', $request->user()->id);
                $results[] = ['id' => $id, 'name' => $names[$id], 'status' => 'queued', 'operation_id' => $operation->id, 'progress_url' => route('admin.domain-operations.progress', $operation, absolute: false)];
            } catch (ValidationException $error) {
                $results[] = ['id' => $id, 'name' => $names[$id] ?? 'Removed domain', 'status' => 'skipped', 'message' => implode(' ', Arr::flatten($error->errors()))];
            } catch (ModelNotFoundException) {
                $results[] = ['id' => $id, 'name' => 'Removed domain', 'status' => 'skipped', 'message' => 'Domain no longer exists.'];
            }
        }

        return response()->json(['results' => $results], 202);
    }
}
