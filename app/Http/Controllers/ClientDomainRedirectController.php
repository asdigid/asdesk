<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Models\HostingDomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClientDomainRedirectController extends Controller
{
    private function target(Request $request, string $kind, int $id): array
    {
        abort_unless($request->user()?->is_active && ! $request->user()->is_admin, 403);
        abort_unless(in_array($kind, ['primary', 'site'], true), 404);
        $domain = $kind === 'site' ? HostingDomain::query()
            ->whereIn('hosting_account_id', $request->user()->clientAccounts()->select('id'))->findOrFail($id) : null;
        $account = $request->user()->clientAccounts()->findOrFail($domain?->hosting_account_id ?? $id);
        if (! in_array($account->status, ['active', 'ssl_pending'], true) || ($domain &&
            (! in_array($domain->kind, ['addon', 'subdomain'], true) || ! in_array($domain->status, ['active', 'ssl_pending', 'dns_pending'], true)))) {
            throw ValidationException::withMessages(['website' => 'Choose an active managed website.']);
        }

        return [$account, $domain];
    }

    public static function validateRules(array $rules): array
    {
        $targets = [];
        foreach ($rules as $rule) {
            foreach (['source', 'target'] as $key) {
                $value = $rule[$key];
                if (! preg_match('#\A/(?:[a-zA-Z0-9_-][a-zA-Z0-9._~-]*(?:/[a-zA-Z0-9_-][a-zA-Z0-9._~-]*)*/?)?\z#D', $value)) {
                    throw ValidationException::withMessages(['rules' => 'Use local paths with simple URL characters and no query string.']);
                }
                foreach (explode('/', $value) as $part) {
                    if (str_starts_with(strtolower($part), 'asdig-')) {
                        throw ValidationException::withMessages(['rules' => 'ASDesk internal paths are reserved.']);
                    }
                }
            }
            if ($rule['source'] === '/' || str_ends_with(strtolower($rule['source']), '.php') || isset($targets[$rule['source']])) {
                throw ValidationException::withMessages(['rules' => 'Use a unique source path other than the site root or a PHP script.']);
            }
            $targets[$rule['source']] = $rule['target'];
        }
        foreach (array_keys($targets) as $source) {
            $seen = [];
            while (isset($targets[$source])) {
                if (isset($seen[$source])) {
                    throw ValidationException::withMessages(['rules' => 'These redirects form a loop.']);
                }
                $seen[$source] = true;
                $source = $targets[$source];
            }
        }

        return array_map(static fn (array $row): array => ['source' => $row['source'], 'target' => $row['target'], 'code' => (int) $row['code']], $rules);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['redirect_read', 'redirect_save'])],
            'site_kind' => ['required', Rule::in(['primary', 'site'])],
            'revision' => ['required_if:action,redirect_save', 'prohibited_unless:action,redirect_save', 'regex:/\A[a-f0-9]{64}\z/'],
            'rules' => ['present_if:action,redirect_save', 'prohibited_unless:action,redirect_save', 'array', 'list', 'max:8'],
            'rules.*' => ['required', 'array:source,target,code'],
            'rules.*.source' => ['required', 'string', 'max:160'],
            'rules.*.target' => ['required', 'string', 'max:160'],
            'rules.*.code' => ['required', 'integer', Rule::in([301, 302])],
            'acknowledge' => $request->input('action') === 'redirect_save' ? ['required', 'accepted'] : ['prohibited'],
            'site' => ['prohibited'], 'path' => ['prohibited'], 'payload' => ['prohibited'], 'command' => ['prohibited'], 'ids' => ['prohibited'],
        ]);
        [$account, $domain] = $this->target($request, $input['site_kind'], $id);
        $save = $input['action'] === 'redirect_save';
        $payload = ['site_kind' => $domain ? 'domain' : 'account', 'site_id' => $id];
        if ($save) {
            $payload += ['revision' => $input['revision'], 'rules' => self::validateRules($input['rules'])];
        }
        $operation = DB::transaction(function () use ($request, $id, $input, $account, $save, $payload): int {
            DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            DB::table('hosting_accounts')->where('id', $account->id)->lockForUpdate()->first();
            if ($input['site_kind'] === 'site') {
                DB::table('hosting_domains')->where('id', $id)->lockForUpdate()->first();
            }
            $this->target($request, $input['site_kind'], $id);
            if (DB::table('account_operations')->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists() ||
                DB::table('hosting_domains')->where('hosting_account_id', $account->id)->whereIn('status', ['queued', 'provisioning'])->exists() ||
                DB::table('domain_operations')->whereIn('hosting_domain_id', HostingDomain::query()->where('hosting_account_id', $account->id)->select('id'))->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['website' => 'Another operation is pending. Wait for it to finish, then retry.']);
            }
            $operation = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $save ? 'client_redirect_apply' : 'client_redirect_read',
                'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the website redirect worker.',
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $operation;
        });

        return response()->json(['progress_url' => route('client.domains.detail', ['kind' => $input['site_kind'], 'id' => $id, 'redirect_operation' => $operation], absolute: false)], 202)->header('Cache-Control', 'no-store, private');
    }

    public function progress(Request $request, string $kind, int $id): JsonResponse
    {
        $this->target($request, $kind, $id);
        $input = $request->validate(['redirect_operation' => ['required', 'integer', 'min:1']]);
        $row = DB::table('server_settings_operations')->where('id', $input['redirect_operation'])
            ->where('requested_by', $request->user()->id)->whereIn('action', ['client_redirect_read', 'client_redirect_apply'])->first();
        abort_unless($row, 404);
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        abort_unless(($payload['site_kind'] ?? '') === ($kind === 'primary' ? 'account' : 'domain') && ($payload['site_id'] ?? null) === $id, 404);
        $done = in_array($row->status, ['succeeded', 'failed'], true);
        $site = null;
        if ($row->status === 'succeeded' && $row->action === 'client_redirect_read') {
            $result = json_decode($row->result ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $site = ['rules' => $result['site']['redirect_rules'] ?? [], 'revision' => $result['site']['redirect_revision'] ?? null];
        }

        $failure = match ($row->message) {
            'Website configuration was customized; automatic changes are refused.',
            'Website configuration differs from the managed template. Review it over SSH.' => 'This website has a custom NGINX configuration. Ask your administrator to review it.',
            'Website configuration changed. Refresh the web server snapshot and try again.' => 'The website configuration changed. Reload its redirects and try again.',
            default => 'The redirect operation stopped. Ask your administrator to check the worker log.',
        };
        if ($row->status === 'failed') {
            $failure .= ' Operation #'.$row->id.'.';
        }

        return response()->json(['done' => $done, 'stage' => $row->stage, 'failed' => $row->status === 'failed', 'site' => $site,
            'message' => $row->status === 'failed' ? $failure : ($done ? ($row->action === 'client_redirect_read' ? 'Redirects loaded.' : 'Redirects saved successfully.') : ($row->status === 'queued' ? $row->message : 'Processing website redirects…'))])->header('Cache-Control', 'no-store, private');
    }
}
