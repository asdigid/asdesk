<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\DatabaseEngineSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ServerSettingsController extends Controller
{
    public function index(): View
    {
        $state = DB::table('server_settings_states')->find(1);

        $recent = $this->recentOperations();
        $panelHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        $webmailProxyOperation = DB::table('server_settings_operations')
            ->where('action', 'service_proxy_apply')->where('payload->proxy_service', 'webmail')
            ->latest('id')->first(['id', 'status', 'message', 'result']);

        return view('server-settings', [
            'webmailProxyOperation' => $webmailProxyOperation,
            'webmailProxyResult' => $webmailProxyOperation?->result ? json_decode($webmailProxyOperation->result, true, flags: JSON_THROW_ON_ERROR) : [],
            'facts' => $state ? json_decode($state->facts, true, 512, JSON_THROW_ON_ERROR) : [],
            'certificateEmail' => AsdigSettingsController::administratorContact()?->administrator_email,
            'checkedAt' => $state?->checked_at,
            'operation' => DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->orderBy('id')->first(),
            'recent' => $recent->take(8),
            'recentHasMore' => $recent->count() > 8,
            'manageTarget' => $panelHost !== '' ? 'https://'.$panelHost.':2087' : '',
            'webmailTarget' => str_starts_with($panelHost, 'manage.') ? 'https://webmail.'.substr($panelHost, 7) : '',
            'mailTarget' => str_starts_with($panelHost, 'manage.') ? 'https://mail.'.substr($panelHost, 7) : '',
        ]);
    }

    private function recentOperations(?int $before = null): Collection
    {
        $query = DB::table('server_settings_operations');
        if ($before !== null) {
            $query->where('id', '<', $before);
        }

        return $query->orderByDesc('id')->limit(9)->get(['id', 'action', 'status', 'message', 'created_at']);
    }

    public function history(Request $request): JsonResponse
    {
        $input = $request->validate(['before' => ['required', 'integer', 'min:1']]);
        $recent = $this->recentOperations((int) $input['before']);

        return response()->json(['operations' => $recent->take(8)->values(), 'has_more' => $recent->count() > 8])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['check', 'dns_health', 'dns_nameserver_setup', 'dns_nameserver_sync', 'dns_nameservers', 'dns_secondary', 'dns_cluster', 'dns_advanced', 'dns_records', 'dns_providers', 'preflight', 'create_dns', 'pin_mail', 'hostname', 'ssl_scan', 'ssl', 'service_proxy_apply'])],
            'hostname' => ['exclude_if:action,check,dns_health,dns_nameserver_setup,dns_nameserver_sync,dns_nameservers,dns_secondary,dns_cluster,dns_advanced,dns_records,dns_providers,ssl_scan,ssl,service_proxy_apply', 'required', 'string', 'max:253', 'not_regex:/\.(?:localhost|local|internal|test|invalid)\z/', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/'],
            'expected_hostname' => ['exclude_if:action,check,dns_health,dns_nameserver_setup,dns_nameserver_sync,dns_nameservers,dns_secondary,dns_cluster,dns_advanced,dns_records,dns_providers,ssl_scan,ssl', 'required', 'string', 'max:253'],
            'proxy_service' => ['exclude_unless:action,service_proxy_apply', 'sometimes', Rule::in(['manage', 'mail', 'webmail'])],
            'manage_target' => ['exclude_unless:action,service_proxy_apply', 'exclude_if:proxy_service,mail,webmail', 'required', 'string', 'max:255', 'regex:/\Ahttps:\/\/(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9](?::2087)?\/?\z/'],
            'mail_target' => ['exclude_unless:action,service_proxy_apply', 'exclude_unless:proxy_service,mail', 'required', 'string', 'max:255', 'regex:/\Ahttps:\/\/(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9](?::443)?\/?\z/'],
            'webmail_target' => ['exclude_unless:action,service_proxy_apply', 'exclude_unless:proxy_service,webmail', 'required', 'string', 'max:255', 'regex:/\Ahttps:\/\/(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9](?::443)?\/?\z/'],
            'nameserver_pair' => ['exclude_unless:action,dns_nameserver_setup', 'required', 'array', 'list', 'size:2'],
            'nameserver_pair.*' => ['required', 'array:name,ipv4,ipv6'],
            'nameserver_pair.*.name' => ['required', 'distinct', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9]{0,61}[a-z0-9]\z/'],
            'nameserver_pair.*.ipv4' => ['required', 'ipv4'],
            'nameserver_pair.*.ipv6' => ['nullable', 'ipv6'],
            'dns_zone' => ['exclude_unless:action,dns_nameservers,dns_secondary,dns_cluster', 'required_if:action,dns_secondary,dns_cluster', 'nullable', 'string', 'max:253', Rule::exists('dns_zones', 'name')->where('editable', true)],
            'advanced_zone' => ['exclude_unless:action,dns_advanced', 'required', 'string', 'max:253', Rule::exists('dns_zones', 'name')],
            'dns_mode' => ['exclude_unless:action,dns_advanced', 'required', Rule::in(['replication', 'replication_disable', 'replication_status', 'replication_notify', 'dnssec_enable', 'dnssec_status', 'dnssec_rollover', 'dnssec_published', 'dnssec_withdrawn'])],
            'dns_peers' => ['exclude_unless:dns_mode,replication', 'required', 'array', 'list', 'min:1', 'max:4'],
            'dns_peers.*' => ['array:ip,key'],
            'dns_peers.*.ip' => ['nullable', 'required_with:dns_peers.*.key', 'ip', 'distinct'],
            'dns_peers.*.key' => ['nullable', 'required_with:dns_peers.*.ip', 'regex:/\Aasdig-xfr-[a-z0-9-]{1,48}\z/', 'distinct'],
            'dns_key_tag' => ['exclude_unless:dns_mode,dnssec_rollover,dnssec_published,dnssec_withdrawn', 'required', 'integer', 'min:0', 'max:65535'],
            'record_domain' => ['exclude_unless:action,dns_records', 'required', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/'],
            'public_domain' => ['exclude_unless:action,dns_providers', 'required', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/i'],
            'peer_ips' => ['exclude_unless:action,dns_cluster', 'required', 'array', 'list', 'min:1', 'max:4'],
            'peer_ips.0' => ['exclude_unless:action,dns_cluster', 'required', 'ip'],
            'peer_ips.*' => ['exclude_unless:action,dns_cluster', 'nullable', 'ip'],
            'secondary_ip' => ['exclude_unless:action,dns_secondary', 'required', 'ip'],
            'services' => ['exclude_unless:action,ssl', 'required', 'array', 'min:1', 'max:4'],
            'services.*' => ['required', 'distinct', Rule::in(['panel', 'hostname_panel', 'postfix', 'dovecot'])],
            'revision' => ['exclude_unless:action,ssl', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'acknowledge' => ['accepted_if:action,hostname,create_dns,pin_mail,ssl,dns_nameserver_setup,dns_nameserver_sync,service_proxy_apply',
                Rule::when($request->input('action') === 'dns_advanced' && $request->input('dns_mode') !== 'replication_status', ['accepted'])],
        ]);
        $operation = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if ($state === null) {
                throw ValidationException::withMessages(['action' => 'The server worker has not published its first snapshot yet. Check the server settings service.']);
            }
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server settings operation is queued or running.']);
            }
            if (! in_array($input['action'], ['check', 'dns_health', 'dns_nameserver_setup', 'dns_nameserver_sync', 'dns_nameservers', 'dns_secondary', 'dns_cluster', 'dns_advanced', 'dns_records', 'dns_providers', 'ssl_scan', 'ssl'], true)) {
                $facts = json_decode($state->facts, true, 512, JSON_THROW_ON_ERROR);
                if (($facts['hostname'] ?? null) !== $input['expected_hostname']) {
                    throw ValidationException::withMessages(['hostname' => 'The hostname changed. Refresh settings before submitting again.']);
                }
            }

            if ($input['action'] === 'ssl') {
                $facts = json_decode($state->facts, true, 512, JSON_THROW_ON_ERROR);
                $inventory = $facts['service_ssl'] ?? [];
                $available = collect($inventory['targets'] ?? [])->where('available', true)->pluck('id')->all();
                if (($inventory['revision'] ?? '') !== $input['revision'] || array_diff($input['services'], $available)) {
                    throw ValidationException::withMessages(['services' => 'Service certificates changed or a service is unavailable. Refresh certificates before applying.']);
                }
            }

            $payload = collect($input)->only(['hostname', 'expected_hostname', 'services', 'revision', 'dns_zone', 'secondary_ip', 'peer_ips', 'record_domain', 'public_domain', 'nameserver_pair', 'manage_target', 'mail_target', 'webmail_target', 'proxy_service'])->all();
            if ($input['action'] === 'ssl') {
                $payload['email'] = Cache::get('asdesk.mail.certificate_contact') ?: AsdigSettingsController::administratorContact()?->administrator_email;
            }
            if ($input['action'] === 'service_proxy_apply') {
                $payload['email'] = AsdigSettingsController::administratorContact()?->administrator_email;
                if (! $payload['email']) {
                    throw ValidationException::withMessages(['action' => 'Set an administrator email in ASDesk Settings before issuing customer service certificates.']);
                }
            }
            if ($input['action'] === 'dns_advanced') {
                $payload = ['dns_zone' => $input['advanced_zone'], 'dns_mode' => $input['dns_mode']];
                if ($input['dns_mode'] === 'replication') {
                    $payload['dns_peers'] = array_values(array_filter($input['dns_peers'], static fn (array $peer): bool => isset($peer['ip'])));
                    if ($payload['dns_peers'] === []) {
                        throw ValidationException::withMessages(['dns_peers' => 'Enter at least one secondary peer and its transfer key name.']);
                    }
                }
                if (isset($input['dns_key_tag'])) {
                    $payload['dns_key_tag'] = (int) $input['dns_key_tag'];
                }
            }

            WorkerWake::afterCommit('server-settings');

            return DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the server settings worker.',
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['operation_id' => $operation, 'progress_url' => route('admin.setup-progress.server-operation', $operation, absolute: false)], 202);
    }

    public function progress(int $operation): JsonResponse
    {
        $row = DB::table('server_settings_operations')->find($operation);
        abort_if($row === null, 404);
        $shortcut = (json_decode($row->payload ?: '{}', true, flags: JSON_THROW_ON_ERROR)['shortcut'] ?? 'mail') === 'webmail' ? 'webmail' : 'mail';
        $steps = match ($row->action) {
            'database_engine_install' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'install' => 'Set up database services', 'verification' => 'Verify database services', 'complete' => 'Complete'],
            'dns_advanced' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Verify managed zone and BIND', 'complete' => 'Finished'],
            'dns_records' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Check DNS records', 'complete' => 'Report ready'],
            'dns_providers' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Compare public and local nameservers', 'complete' => 'Report ready'],
            'dns_cluster' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Compare authoritative SOA serials across peers', 'complete' => 'Report ready'],
            'dns_secondary' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Compare authoritative SOA serials', 'complete' => 'Report ready'],
            'dns_nameserver_setup' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Verify BIND and save defaults', 'complete' => 'Defaults saved'],
            'dns_nameserver_sync' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Update protected nameserver records in managed zones', 'complete' => 'Zones synchronized'],
            'dns_nameservers' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Check public nameserver records', 'complete' => 'Report ready'],
            'bind_conf_read', 'bind_conf_review' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Read or validate BIND configuration', 'complete' => 'Ready'],
            'bind_conf_apply' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'backup' => 'Save recovery copy', 'verification' => 'Validate and verify BIND', 'complete' => 'Complete'],
            'dns_health' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Check BIND and local DNS', 'complete' => 'Report ready'],
            'php_release_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Discover available PHP releases', 'complete' => 'Releases ready'],
            'php_release_plan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Resolve exact PHP replacements', 'complete' => 'Plan ready'],
            'php_release_apply' => ['queued' => 'Queued', 'validating' => 'Validate reviewed release', 'download' => 'Download and verify signatures', 'backup' => 'Save configuration recovery copies', 'install' => 'Change PHP release packages', 'verification' => 'Verify PHP and FPM', 'complete' => 'Complete'],
            'php_extensions_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Check optional module controls', 'complete' => 'Controls ready'],
            'php_extension_batch' => ['queued' => 'Queued', 'validating' => 'Validate reviewed batch', 'backup' => 'Save extension recovery copies', 'php' => 'Apply extension settings', 'verification' => 'Verify modules and reload FPM', 'complete' => 'Complete'],
            'php_extension_toggle' => ['queued' => 'Queued', 'validating' => 'Validate reviewed extension state', 'backup' => 'Save recovery copy', 'php' => 'Change extension INI state', 'verification' => 'Verify and reload FPM', 'complete' => 'Complete'],
            'ffmpeg_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Check FFmpeg and codecs', 'complete' => 'Inventory ready'],
            'ffmpeg_plan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Resolve FFmpeg package plan', 'complete' => 'Plan ready'],
            'ffmpeg_install' => ['queued' => 'Queued', 'validating' => 'Validate reviewed packages', 'download' => 'Download and verify signatures', 'install' => 'Install additional packages', 'verification' => 'Verify FFmpeg and FFprobe', 'complete' => 'Complete'],
            'ioncube_plan' => ['queued' => 'Queued', 'validating' => 'Validate runtime compatibility', 'download' => 'Download official loader for review', 'verification' => 'Inspect matching archive member', 'complete' => 'Review ready'],
            'ioncube_install' => ['queued' => 'Queued', 'validating' => 'Validate reviewed bytes and runtime', 'backup' => 'Record rollback state', 'php' => 'Install and test loader', 'verification' => 'Reload and verify FPM', 'complete' => 'Complete'],
            'php_ini_read' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Read complete php.ini', 'complete' => 'File loaded'],
            'php_ini_write' => ['queued' => 'Queued', 'validating' => 'Validate runtime and unchanged source', 'backup' => 'Back up php.ini', 'php' => 'Test PHP-FPM configuration', 'verification' => 'Reload and verify PHP', 'complete' => 'Complete'],
            'php_version_plan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Resolve package plan', 'complete' => 'Plan ready'],
            'php_install' => ['queued' => 'Queued', 'validating' => 'Validate reviewed packages', 'download' => 'Download and verify signatures', 'install' => 'Install additional packages', 'verification' => 'Verify CLI and FPM', 'complete' => 'Complete'],
            'php_runtime_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Read CLI runtimes', 'complete' => 'Complete'],
            'php_cli' => ['queued' => 'Queued', 'validating' => 'Validate CLI default', 'apply' => 'Change CLI default', 'verification' => 'Verify CLI executable', 'complete' => 'Complete'],
            'web_mail_path_apply' => ['queued' => 'Queued', 'validating' => 'Check hosted domains and conflicts', 'backup' => 'Save each eligible website configuration', 'apply' => 'Apply inherited webmail settings', 'verification' => 'Validate and reload NGINX', 'complete' => 'Complete'],
            'web_host_apply' => ['queued' => 'Queued', 'validating' => 'Validate website and settings', 'backup' => 'Save previous configuration', 'apply' => 'Write website configuration', 'verification' => 'Test configuration and reload NGINX', 'complete' => 'Complete'],
            'web_redirect_apply' => ['queued' => 'Queued', 'validating' => 'Validate website and rules', 'backup' => 'Save previous configuration', 'apply' => 'Write redirect rules', 'verification' => 'Test configuration and reload NGINX', 'complete' => 'Complete'],
            'retired_config_cleanup' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Check DNS and remove retired configuration', 'complete' => 'Complete'],
            'web_settings_apply' => ['queued' => 'Queued', 'validating' => 'Validate administrator and revision', 'backup' => 'Save rollback settings', 'apply' => 'Write managed defaults', 'verification' => 'Test configuration and reload NGINX', 'complete' => 'Complete'],
            'web_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Check NGINX and managed configurations', 'complete' => 'Snapshot collected'],
            'disk_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Read filesystem capacity', 'complete' => 'Complete'],
            'startup_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Read startup settings', 'complete' => 'Complete'],
            'service_startup' => ['queued' => 'Queued', 'validating' => 'Validate service and protection rules', 'backup' => 'Save recovery setting', 'apply' => 'Change automatic startup', 'verification' => 'Verify startup setting', 'complete' => 'Complete'],
            'service_runtime' => ['queued' => 'Queued', 'validating' => 'Validate reviewed service state', 'backup' => 'Record current settings', 'apply' => 'Apply service action', 'verification' => 'Verify service state', 'complete' => 'Complete'],
            'services_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Read service status', 'complete' => 'Complete'],
            'time_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Read clock and synchronization status', 'complete' => 'Complete'],
            'timezone' => ['queued' => 'Queued', 'validating' => 'Validate current timezone', 'backup' => 'Save recovery settings', 'apply' => 'Change system timezone', 'verification' => 'Verify timezone', 'complete' => 'Complete'],
            'php_scan' => ['queued' => 'Queued', 'validating' => 'Validate administrator', 'verification' => 'Read PHP inventory', 'complete' => 'Complete'],
            'php_config' => ['queued' => 'Queued', 'validating' => 'Validate PHP configuration', 'backup' => 'Save rollback copy', 'php' => 'Test INI and FPM configuration', 'verification' => 'Reload and verify FPM', 'complete' => 'Complete'],
            'backup_delete' => ['queued' => 'Queued', 'validating' => 'Validate backup selection', 'cleanup' => 'Delete selected archive copies', 'complete' => 'Complete'],
            'ssl' => ['queued' => 'Queued', 'validating' => 'Validate service configuration', 'certificate' => 'Reuse, renew or issue certificate', 'install' => 'Install and verify TLS', 'complete' => 'Complete'],
            'ssl_scan' => ['queued' => 'Queued', 'validating' => 'Read service certificates', 'complete' => 'Complete'],
            'hostname' => ['queued' => 'Queued', 'validating' => 'Validate hostname', 'backup' => 'Back up and preserve mail identity', 'apply' => 'Change server hostname', 'verification' => 'Verify hostname and mail identity', 'dns' => 'Create missing hostname A record', 'complete' => 'Complete'],
            'preflight' => ['queued' => 'Queued', 'validating' => 'Read hostname and mail identity', 'dns' => 'Check public DNS and authority', 'complete' => 'Complete'],
            'create_dns' => ['queued' => 'Queued', 'validating' => 'Validate authority and ownership', 'dns' => 'Back up, publish A record and verify zone', 'complete' => 'Complete'],
            'pin_mail' => ['queued' => 'Queued', 'validating' => 'Read mail identity', 'backup' => 'Back up Postfix settings', 'apply' => 'Preserve mail identity', 'verification' => 'Verify unchanged mail identity', 'complete' => 'Complete'],
            'service_proxy_apply' => ['queued' => 'Queued', 'validating' => 'Check hosted domains and proxy targets', 'dns' => 'Verify customer service DNS', 'certificate' => 'Issue customer hostname certificates', 'apply' => 'Build white-label service proxies', 'verification' => 'Validate and reload NGINX', 'complete' => 'Complete'],
            default => ['queued' => 'Queued', 'validating' => 'Read server identity', 'dns' => 'Check public DNS and PTR', 'complete' => 'Complete'],
        };
        abort_if(in_array($row->action, ['web_log_read', 'web_log_enable', 'monitoring_log_read', 'sar_today', 'sar_yesterday', 'netdata_read', ...LiveInventoryController::TOOL_REPORTS], true), 404);
        abort_if(in_array($row->action, SslCertificatesController::ACTIONS, true), 404);
        $result = $row->result ? json_decode($row->result, true, 512, JSON_THROW_ON_ERROR) : null;
        if (in_array($row->action, ['php_ini_read', 'php_ini_write', 'bind_conf_read', 'bind_conf_review'], true)) {
            unset($result['file'], $result['diff']);
        }
        $completed = $row->status === 'succeeded';
        $busy = in_array($row->status, ['queued', 'running'], true);
        $index = $completed ? count($steps) - 1 : (array_key_exists($row->stage, $steps) ? array_search($row->stage, array_keys($steps), true) : null);
        $rows = [];
        foreach ($steps as $key => $label) {
            $position = count($rows);
            $rows[] = ['key' => $key, 'label' => $label, 'state' => $completed || ($index !== null && $position < $index) ? 'done' : ($position === $index ? ($busy ? 'running' : 'failed') : 'waiting'), 'seconds' => null, 'started' => null];
        }

        return response()->json([
            'kind' => 'server-operation', 'id' => (int) $row->id, 'name' => match ($row->action) {
                'database_engine_install' => 'Database engine setup', 'php_release_scan' => 'Discover PHP releases', 'php_release_plan' => 'Review PHP upgrade or downgrade', 'php_release_apply' => 'Change PHP patch release', 'php_extensions_scan' => 'Check optional PHP extension controls', 'php_extension_batch' => 'Apply PHP extension changes', 'php_extension_toggle' => 'Change optional PHP extension', 'ffmpeg_scan' => 'Refresh FFmpeg inventory', 'ffmpeg_plan' => 'Review FFmpeg installation', 'ffmpeg_install' => 'Install FFmpeg', 'ioncube_plan' => 'Review ionCube Loader', 'ioncube_install' => 'Install ionCube Loader', 'php_ini_read' => 'Load complete php.ini', 'php_ini_write' => 'Save complete php.ini', 'php_version_plan' => 'Review PHP installation', 'php_install' => 'Install PHP packages', 'php_runtime_scan' => 'Refresh CLI runtimes', 'php_cli' => 'Change server CLI default', 'web_scan' => 'Check web server', 'retired_config_cleanup' => 'Remove retired NGINX configuration', 'web_settings_apply' => 'Update NGINX settings', 'web_redirect_apply' => 'Update website redirects', 'web_host_apply' => 'Update website configuration', 'web_mail_path_apply' => 'Global /'.$shortcut.' default', 'disk_scan' => 'Refresh disk usage', 'startup_scan' => 'Refresh startup settings', 'service_startup' => 'Change service startup', 'service_runtime' => 'Control service runtime', 'services_scan' => 'Refresh service status', 'time_scan' => 'Refresh clock status', 'timezone' => 'Change system timezone', 'php_scan' => 'Refresh PHP inventory', 'php_config' => 'Update PHP settings', 'backup_delete' => 'Delete backups', 'ssl' => 'Service SSL', 'ssl_scan' => 'Service certificate inventory', 'service_proxy_apply' => 'Customer service proxies', 'hostname' => 'Server hostname', 'preflight' => 'Hostname readiness', 'create_dns' => 'Hostname A record', 'pin_mail' => 'Preserve mail identity', default => 'Server identity and mail readiness'
            },
            'heading' => match (true) {
                $row->action === 'database_engine_install' => $busy ? 'Setting up database engines' : ($completed ? 'Database setup completed' : 'Database setup stopped'),
                in_array($row->action, ['php_release_scan', 'php_release_plan', 'php_release_apply'], true) => $busy ? 'Processing PHP releases' : ($completed ? 'PHP release operation completed' : 'PHP release operation stopped'),
                in_array($row->action, ['php_extensions_scan', 'php_extension_toggle', 'php_extension_batch'], true) => $busy ? 'Processing optional PHP extensions' : ($completed ? 'Extension operation completed' : 'Extension operation stopped'),
                in_array($row->action, ['ffmpeg_scan', 'ffmpeg_plan', 'ffmpeg_install'], true) => $busy ? 'Processing FFmpeg' : ($completed ? 'FFmpeg operation completed' : 'FFmpeg operation stopped'),
                in_array($row->action, ['ioncube_plan', 'ioncube_install'], true) => $busy ? 'Processing ionCube Loader' : ($completed ? 'ionCube operation completed' : 'ionCube operation stopped'),
                $row->action === 'php_ini_read' => $busy ? 'Loading complete php.ini' : ($completed ? 'php.ini loaded — no changes made' : 'php.ini could not be loaded'),
                $row->action === 'php_ini_write' => $busy ? 'Saving complete php.ini' : ($completed ? 'php.ini saved and PHP verified' : 'php.ini save stopped'),
                in_array($row->action, ['startup_scan', 'service_startup', 'service_runtime'], true) => $busy ? 'Processing service startup settings' : ($completed ? 'Startup operation completed' : 'Startup operation stopped'),
                $row->action === 'dns_records' => $busy ? 'Checking DNS records' : ($completed ? 'DNS record report ready' : 'DNS record check stopped'),
                $row->action === 'dns_providers' => $busy ? 'Checking public DNS providers' : ($completed ? 'DNS provider report ready' : 'DNS provider check stopped'),
                $row->action === 'dns_cluster' => $busy ? 'Checking DNS cluster' : ($completed ? 'DNS cluster report ready' : 'DNS cluster check stopped'),
                $row->action === 'dns_secondary' => $busy ? 'Checking secondary DNS' : ($completed ? 'Secondary DNS report ready' : 'Secondary DNS check stopped'),
                $row->action === 'dns_nameserver_setup' => $busy ? 'Saving nameserver defaults' : ($completed ? 'Nameserver defaults saved' : 'Nameserver setup stopped'),
                $row->action === 'dns_nameserver_sync' => $busy ? 'Syncing protected nameserver records' : ($completed ? 'Existing zones synchronized' : 'Nameserver sync stopped'),
                $row->action === 'dns_nameservers' => $busy ? 'Checking nameservers' : ($completed ? 'Nameserver report ready' : 'Nameserver check stopped'),
                str_starts_with($row->action, 'bind_conf_') => $busy ? 'Processing BIND configuration' : ($completed ? 'BIND operation complete' : 'BIND operation stopped'),
                $row->action === 'dns_health' => $busy ? 'Checking DNS server' : ($completed ? 'DNS report ready' : 'DNS check stopped'),
                $row->action === 'web_mail_path_apply' => $busy ? "Applying global /{$shortcut} default" : ($completed ? (($result['remaining'] ?? 0) > 0 ? "Global /{$shortcut} batch completed; continuing automatically" : "Global /{$shortcut} checks complete; review skipped domains") : "Global /{$shortcut} update stopped"),
                $row->action === 'web_host_apply' => $busy ? 'Updating website configuration' : ($completed ? 'Website configuration saved' : 'Website configuration update stopped'),
                $row->action === 'web_redirect_apply' => $busy ? 'Updating website redirects' : ($completed ? 'Redirect update complete' : 'Redirect update stopped'),
                $row->action === 'web_settings_apply' => $busy ? 'Updating NGINX settings' : ($completed ? 'NGINX update complete' : 'NGINX update stopped'),
                $row->action === 'web_scan' => $busy ? 'Checking NGINX configuration' : ($completed ? 'Web server snapshot collected; review results' : 'Web server check stopped'),
                $row->action === 'service_proxy_apply' => $busy ? 'Applying customer service proxies' : ($completed ? 'Customer service proxies applied' : 'Customer service proxy update stopped'),
                $row->action === 'services_scan' => $busy ? 'Reading service status' : ($completed ? 'Service check completed' : 'Service check stopped'),
                in_array($row->action, ['time_scan', 'timezone'], true) => $busy ? 'Processing date and time settings' : ($completed ? 'Date and time operation completed' : 'Date and time operation stopped'),
                in_array($row->action, ['php_scan', 'php_config'], true) => $busy ? 'Processing PHP settings' : ($completed ? 'PHP operation completed' : 'PHP operation stopped'),
                $row->action === 'backup_delete' => $busy ? 'Deleting backup copies' : ($completed ? 'Backup deletion completed' : 'Backup deletion stopped'),
                $row->action === 'preflight' => $busy ? 'Checking hostname readiness' : ($completed ? 'Readiness check complete' : 'Readiness check unavailable'),
                default => $busy ? 'Processing server settings' : ($completed ? 'Server settings operation completed' : 'Server settings operation stopped'),
            },
            'status' => $completed ? 'completed' : ($busy ? $row->status : 'failed'), 'stage' => $row->stage, 'index' => $index, 'steps' => $rows,
            'busy' => $busy, 'completed' => $completed, 'attention' => $completed && isset($result['dns_status']) && ! in_array($result['dns_status'], ['ready', 'created'], true), 'failed' => ! $busy && ! $completed,
            'result' => $result, 'action' => $row->action,
            ...($row->action === 'database_engine_install' ? ['enabled_engines' => array_keys(DatabaseEngineSettings::tabs())] : []),
            'queue_seconds' => $row->started_at ? max(0, strtotime($row->started_at.' UTC') - strtotime($row->created_at.' UTC')) : null,
            'execution_seconds' => $row->started_at && $row->finished_at ? max(0, strtotime($row->finished_at.' UTC') - strtotime($row->started_at.' UTC')) : null,
            'message' => $row->message, 'created' => strtotime($row->created_at.' UTC'), 'finished' => $row->finished_at ? strtotime($row->finished_at.' UTC') : null,
            'server_now' => now()->getTimestamp(), 'detail_url' => $row->action === 'web_mail_path_apply'
                ? route('admin.web-server.index', ['tab' => 'domains'], absolute: false)
                : route('admin.server-settings.index', absolute: false),
        ])->header('Cache-Control', 'no-store, private');
    }
}
