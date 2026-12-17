<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Models\AccountOperation;
use App\Models\DomainOperation;
use App\Models\HostingDomain;
use App\Models\Reseller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResellerSslController extends Controller
{
    private const CUSTOM_ACTIONS = ['ssl_generate', 'ssl_preview', 'ssl_install'];

    public function show(Request $request, Reseller $reseller): View|JsonResponse
    {
        if ($request->has('operation')) {
            abort_unless($reseller->allows('ssl'), 403);

            return $this->progress($request, $reseller);
        }

        $tab = $request->query('tab') === 'custom' ? 'custom' : 'autossl';
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'account' => ['nullable', 'integer', 'min:1'],
            'ssl' => ['nullable', Rule::in(['issued', 'pending', 'not_requested', 'not_checked'])],
            'per_page' => ['nullable', Rule::in([10, 20, 50])],
        ]);
        $accounts = collect();
        $sites = null;
        $inventory = [];
        if ($reseller->allows('ssl')) {
            $accounts = $reseller->accounts()->whereIn('status', ['active', 'ssl_pending'])->orderBy('username')->get(['id', 'username']);
            $primary = $reseller->accounts()->whereIn('status', ['active', 'ssl_pending'])
                ->selectRaw("hosting_accounts.id as id, hosting_accounts.id as account_id, primary_domain as hostname, username, 'primary' as kind, ssl_status");
            $additional = DB::table('hosting_domains as domains')->join('hosting_accounts as accounts', 'accounts.id', '=', 'domains.hosting_account_id')
                ->whereIn('accounts.id', $accounts->pluck('id'))->whereIn('domains.kind', ['addon', 'subdomain'])
                ->whereIn('domains.status', ['active', 'ssl_pending', 'dns_pending'])
                ->select('domains.id', 'accounts.id as account_id', 'domains.name as hostname', 'accounts.username', 'domains.kind', 'domains.ssl_status');
            $query = DB::query()->fromSub($primary->unionAll($additional), 'ssl_sites')->orderBy('hostname')->orderBy('account_id')->orderBy('id');
            $sites = $tab === 'custom' ? $query->get() : $query
                ->when($filters['account'] ?? null, fn ($query, $account) => $query->where('account_id', $account))
                ->when($filters['ssl'] ?? null, fn ($query, $status) => $query->where('ssl_status', $status))
                ->when($filters['q'] ?? null, fn ($query, $search) => $query->where(fn ($match) => $match
                    ->whereLike('hostname', '%'.$search.'%')->orWhereLike('username', '%'.$search.'%')))
                ->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
            $inventory = json_decode(DB::table('server_settings_states')->where('id', 1)->value('facts') ?? '{}', true)['ssl_workspace'] ?? [];
            $inventory['rows'] = collect($inventory['rows'] ?? [])->keyBy('id');
        }

        return view('reseller-page-certificates', compact('reseller', 'tab', 'accounts', 'sites', 'inventory', 'filters'));
    }

    public function store(Request $request, SslCertificatesController $certificates): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['ssl_inventory', ...self::CUSTOM_ACTIONS])],
            'target' => ['required_unless:action,ssl_inventory', 'nullable', 'regex:/\A(?:account|site)-[1-9][0-9]{0,17}\z/'],
        ]);

        return DB::transaction(function () use ($request, $certificates, $input): JsonResponse {
            $reseller = Reseller::forLogin($request->user(), true);
            abort_unless($reseller->allows('ssl'), 403);
            if ($input['action'] === 'ssl_inventory') {
                $account = $reseller->accounts()->whereIn('status', ['active', 'ssl_pending'])->orderBy('id')->firstOrFail();
                DB::table('server_settings_states')->insertOrIgnore(['id' => 1, 'facts' => '{}', 'checked_at' => now()]);
                DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
                if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                    throw ValidationException::withMessages(['action' => 'A server operation is in progress. Try again after it finishes.']);
                }
                WorkerWake::afterCommit('server-settings');
                $id = DB::table('server_settings_operations')->insertGetId([
                    'requested_by' => $request->user()->id, 'action' => 'client_ssl_inventory', 'status' => 'queued',
                    'stage' => 'queued', 'message' => 'Waiting to refresh certificates.',
                    'payload' => json_encode(['reseller_account' => $account->id], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return $this->queued($account->id, $id);
            }

            [$kind, $id] = explode('-', $input['target']);
            $site = $kind === 'site' ? HostingDomain::whereIn('kind', ['addon', 'subdomain'])
                ->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])->findOrFail($id) : null;
            $account = $reseller->accounts()->whereIn('status', ['active', 'ssl_pending'])->findOrFail($site?->hosting_account_id ?? $id);
            $target = $site?->name ?? $account->primary_domain;
            $scope = ['reseller_account' => $account->id, 'reseller_target' => $input['target'], 'reseller_hostname' => $target];
            if ($input['action'] === 'ssl_generate') {
                $request->merge(['hostname' => $target]);
            } else {
                $preview = $input['action'] === 'ssl_preview';
                $key = $preview ? 'generated' : 'review';
                $reference = $request->validate([$key => ['required', 'integer', 'min:1']]);
                $row = DB::table('server_settings_operations')->where('id', $reference[$key])->where('requested_by', $request->user()->id)
                    ->where('action', $preview ? 'ssl_generate' : 'ssl_preview')->where('status', 'succeeded')->firstOrFail();
                abort_unless(array_intersect_key(json_decode($row->payload, true), $scope) === $scope, 404);
                $request->merge(['source' => 'generated']);
            }
            $result = $certificates->store($request, $scope)->getData(true);

            return $this->queued($account->id, (int) basename($result['progress_url']));
        });
    }

    private function queued(int $account, int $operation): JsonResponse
    {
        return response()->json(['progress_url' => route('reseller.workspace.show', [
            'section' => 'ssl', 'queue' => 'server', 'operation' => $operation, 'account' => $account,
        ], absolute: false)], 202)->header('Cache-Control', 'no-store, private');
    }

    private function progress(Request $request, Reseller $reseller): JsonResponse
    {
        $input = $request->validate([
            'account' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'integer', 'min:1'],
            'queue' => ['required', Rule::in(['account', 'domain', 'server'])],
        ]);
        $account = $reseller->accounts()->findOrFail($input['account']);
        $actor = $request->user()->id;
        $query = match ($input['queue']) {
            'account' => AccountOperation::query()->where('hosting_account_id', $account->id)->whereIn('action', ['ssl', 'edit']),
            'domain' => DomainOperation::query()->whereIn('hosting_domain_id', HostingDomain::where('hosting_account_id', $account->id)->select('id'))
                ->where('action', 'ssl')->where('payload->changes->reseller_account', $account->id),
            'server' => DB::table('server_settings_operations')->whereIn('action', ['ssl_website_renew', 'client_ssl_inventory', ...self::CUSTOM_ACTIONS])
                ->where('payload->reseller_account', $account->id),
        };
        $row = $query->where('requested_by', $actor)->where('id', $input['operation'])->firstOrFail();
        $result = $input['queue'] === 'server' && $row->status === 'succeeded' ? json_decode($row->result ?? '{}', true) : [];
        $finished = ! in_array($row->status, ['queued', 'running'], true);

        return response()->json([
            'id' => $row->id, 'status' => $row->status, 'stage' => $row->stage, 'done' => $finished,
            'message' => $row->message, 'pem' => $row->action === 'ssl_generate' ? ($result['pem'] ?? '') : '',
        ])->header('Cache-Control', 'no-store, private');
    }
}
