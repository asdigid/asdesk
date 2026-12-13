<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebServerController extends Controller
{
    private const HISTORY_ACTIONS = ['web_scan', 'web_settings_apply', 'web_mail_path_apply', 'web_redirect_apply', 'web_host_apply', 'retired_config_cleanup'];

    public function index(Request $request): View|Response
    {
        $domainHostnames = $request->query('tab') === 'conf-editor'
            ? DB::table('hosting_domains')->pluck('name', 'id')
            : collect();

        $search = $request->query('retired_q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 253) : '';
        $sizes = [10, 20, 25, 50];
        $size = $request->query('retired_size');
        $size = is_string($size) && in_array($size, array_map('strval', $sizes), true) ? (int) $size : 10;
        $retirements = null;
        $retiredHostsInUse = collect();
        $duplicateRetiredHosts = collect();
        if ($request->query('tab') === 'conf-editor') {
            $retiredConfigs = DB::table('domain_operations')->where('action', 'delete')->where('status', 'succeeded')
                ->whereNull('payload->retired_config_removed_at');
            $retirements = (clone $retiredConfigs)
                ->when($search !== '', fn ($query) => $query->whereRaw("domain_name LIKE ? ESCAPE '!'", [
                    '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%',
                ]))->latest('id')->paginate($size, ['id', 'domain_name', 'updated_at'], 'retired_page')
                ->appends(['tab' => 'conf-editor', 'retired_q' => $search, 'retired_size' => $size]);

            $hostnames = $retirements->pluck('domain_name')->unique();
            if ($hostnames->isNotEmpty()) {
                $retiredHostsInUse = DB::table('hosting_domains')->whereIn('name', $hostnames)->pluck('name')
                    ->merge(DB::table('hosting_accounts')->whereIn('primary_domain', $hostnames)
                        ->whereNotIn('status', ['deleted', 'failed'])->pluck('primary_domain'))
                    ->mapWithKeys(fn ($hostname) => [strtolower($hostname) => true]);
                $duplicateRetiredHosts = $retiredConfigs->whereIn('domain_name', $hostnames)
                    ->groupBy('domain_name')->havingRaw('COUNT(*) > 1')->pluck('domain_name')
                    ->mapWithKeys(fn ($hostname) => [strtolower($hostname) => true]);
            }

            if ($request->header('X-ASDIG-Retired-Table') === '1') {
                return response()->view('web-retired-config-table', compact('retirements', 'retiredHostsInUse', 'duplicateRetiredHosts'))
                    ->header('Cache-Control', 'no-store, private')->header('Vary', 'X-ASDIG-Retired-Table');
            }
        }

        $domainAccounts = collect();
        if ($request->query('tab') === 'domains') {
            $domainAccounts = DB::table('hosting_accounts')->whereIn('status', ['active', 'ssl_pending'])
                ->orderBy('username')->get(['id', 'username', 'primary_domain', 'php_version']);
            $sites = DB::table('hosting_domains')->whereIn('status', ['active', 'ssl_pending', 'dns_pending'])
                ->whereIn('kind', ['addon', 'subdomain'])->orderBy('name')
                ->get(['hosting_account_id', 'name', 'kind', 'php_version'])->groupBy('hosting_account_id');
            foreach ($domainAccounts as $account) {
                $account->sites = $sites->get($account->id, collect());
            }
        }

        return view('web-server', WebSiteDiagnosticsController::viewData() + [
            'domainAccounts' => $domainAccounts, 'domainHostnames' => $domainHostnames, 'retirements' => $retirements,
            'retiredSearch' => $search, 'retiredSize' => $size, 'retiredSizes' => $sizes,
            'retiredHostsInUse' => $retiredHostsInUse, 'duplicateRetiredHosts' => $duplicateRetiredHosts,
            'webHistory' => $request->query('checks') === 'all'
                ? DB::table('server_settings_operations')->whereIn('action', self::HISTORY_ACTIONS)
                    ->latest('id')->paginate(25, ['id', 'status', 'message', 'created_at'], 'checks_page')
                    ->withQueryString()->fragment('web-checks')
                : null,
        ]);
    }

    public function status(): JsonResponse
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];

        $reports = DB::table('server_settings_operations')->where('action', 'web_mail_path_apply')->whereNotNull('result')->latest('id');
        $manageReport = (clone $reports)->where('payload->shortcut', 'manage')->value('result');
        $liteReport = (clone $reports)->where('payload->shortcut', 'webmail')->value('result');
        $report = $reports->where(fn ($query) => $query->whereNull('payload->shortcut')->orWhere('payload->shortcut', 'mail'))->value('result');

        return response()->json([
            'manage_report' => $manageReport ? json_decode($manageReport, true, flags: JSON_THROW_ON_ERROR) : null,
            'webmail_lite_report' => $liteReport ? json_decode($liteReport, true, flags: JSON_THROW_ON_ERROR) : null,
            'webmail_report' => $report ? json_decode($report, true, flags: JSON_THROW_ON_ERROR) : null,
            'inventory' => $facts['web_server'] ?? null,
            'inventory_error' => $facts['web_server_error'] ?? null,
            'busy' => DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists(),
            'operations' => DB::table('server_settings_operations')->whereIn('action', self::HISTORY_ACTIONS)->latest('id')->limit(10)->get(['id', 'status', 'message', 'created_at']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $requestedAction = $request->input('action');
        $mutating = in_array($requestedAction, ['web_settings_apply', 'web_mail_path_apply', 'web_redirect_apply', 'web_host_apply'], true);
        $input = $request->validate([
            'action' => ['required', Rule::in(['web_scan', 'web_settings_apply', 'web_mail_path_apply', 'web_redirect_apply', 'web_host_apply', 'retired_config_cleanup'])],
            'retirement_id' => ['exclude_unless:action,retired_config_cleanup', 'required_without:retirement_ids', 'prohibits:retirement_ids', 'integer', 'min:1'],
            'retirement_ids' => ['exclude_unless:action,retired_config_cleanup', 'required_without:retirement_id', 'array', 'list', 'min:1', 'max:50'],
            'retirement_ids.*' => ['integer', 'min:1', 'distinct'],
            'revision' => [$mutating && $requestedAction !== 'web_mail_path_apply' ? 'required' : 'prohibited', 'regex:/\A[a-f0-9]{64}\z/'],
            'enabled' => ['required_if:action,web_mail_path_apply', 'prohibited_unless:action,web_mail_path_apply', 'integer', Rule::in([0, 1])],
            'shortcut' => ['prohibited_unless:action,web_mail_path_apply', 'sometimes', Rule::in(['mail', 'webmail', 'manage'])],
            'body_size_mb' => ['present_if:action,web_settings_apply', 'prohibited_unless:action,web_settings_apply', 'nullable', 'integer', 'min:1', 'max:2048'],
            'acknowledge' => $mutating
                ? ['accepted']
                : ['prohibited'],
            'site' => ['required_if:action,web_redirect_apply,web_host_apply', 'prohibited_unless:action,web_redirect_apply,web_host_apply', 'string', 'max:255'],
            'overrides' => ['present_if:action,web_host_apply', 'prohibited_unless:action,web_host_apply', 'array:client_max_body_size,client_body_timeout,keepalive_timeout,webmail_path,webmail_lite_path,manage_path'],
            'overrides.client_max_body_size' => ['integer', 'min:1', 'max:2048'],
            'overrides.client_body_timeout' => ['integer', 'min:1', 'max:300'],
            'overrides.keepalive_timeout' => ['integer', 'min:0', 'max:300'],
            'overrides.webmail_path' => ['integer', Rule::in([0, 1])],
            'overrides.webmail_lite_path' => ['integer', Rule::in([0, 1])],
            'overrides.manage_path' => ['integer', Rule::in([0, 1])],
            'rules' => ['present_if:action,web_redirect_apply', 'prohibited_unless:action,web_redirect_apply', 'array', 'list', 'max:8'],
            'rules.*' => ['required', 'array:source,target,code'],
            'rules.*.source' => ['required', 'string', 'max:160'],
            'rules.*.target' => ['required', 'string', 'max:160'],
            'rules.*.code' => ['required', 'integer', Rule::in([301, 302])],
            'path' => ['prohibited'], 'command' => ['prohibited'], 'payload' => ['prohibited'],
        ]);
        $action = $input['action'];
        $payload = match ($action) {
            'retired_config_cleanup' => isset($input['retirement_ids'])
                ? ['retirement_ids' => array_map('intval', $input['retirement_ids'])]
                : ['retirement_id' => (int) $input['retirement_id']],
            'web_mail_path_apply' => ['enabled' => (int) $input['enabled'], ...(isset($input['shortcut']) ? ['shortcut' => $input['shortcut']] : [])],
            'web_settings_apply' => [
                'revision' => $input['revision'],
                'body_size_mb' => $input['body_size_mb'] === null ? null : (int) $input['body_size_mb'],
            ],
            'web_host_apply' => [
                'revision' => $input['revision'],
                'site' => $input['site'],
                'overrides' => (object) array_map('intval', $input['overrides']),
            ],
            'web_redirect_apply' => [
                'revision' => $input['revision'],
                'site' => $input['site'],
                'rules' => ClientDomainRedirectController::validateRules($input['rules']),
            ],
            default => (object) [],
        };

        $identifier = DB::transaction(function () use ($request, $action, $payload): int {
            DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if ($action !== 'web_redirect_apply' && DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $action, 'status' => 'queued', 'stage' => 'queued',
                'message' => match ($action) {
                    'retired_config_cleanup' => 'Waiting to check the retired NGINX configuration.',
                    'web_settings_apply' => 'Waiting to apply managed NGINX settings.',
                    'web_host_apply' => 'Waiting to apply website configuration.',
                    'web_mail_path_apply' => 'Waiting to apply the global website shortcut default to hosted domains.',
                    'web_redirect_apply' => 'Waiting to apply website redirect rules.',
                    default => 'Waiting to check NGINX configuration and managed virtual hosts.',
                },
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        return response()->json(['operation_id' => $identifier], 202)->header('Cache-Control', 'no-store, private');
    }
}
