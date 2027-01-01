<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SecurityCenterController extends Controller
{
    public const TITLES = [
        'login-security' => 'Login Security',
        'user-monitoring' => 'User Monitoring',
        'selinux' => 'SELinux',
        'process-security' => 'Process Security',
        'resource-limits' => 'Resource Limits & Cgroups',
        'user-limits' => 'User Limits',
        'malware-scanner' => 'Malware Scanner',
        'rkhunter' => 'RKHunter',
        'lynis' => 'Lynis',
        'symlink-scanner' => 'Symlink Scanner',
        'shell-access' => 'Shell Access',
        'ssh-configuration' => 'SSH Configuration',
        'ssh-keys' => 'SSH Keys',
        'ssh-login-manager' => 'SSH Login Manager',
        'firewall-rules' => 'Firewall Rules',
        'modsecurity' => 'ModSecurity',
        'access-rules' => 'Access Rules',
        'ssl-certificates' => 'SSL Certificates',
    ];

    private const ACTIONS = [
        'login-security' => ['revoke-sessions'],
        'malware-scanner' => ['scan-start', 'scan-cancel'],
        'rkhunter' => ['scan-start', 'scan-cancel'],
        'lynis' => ['scan-start', 'scan-cancel'],
        'symlink-scanner' => ['scan-start', 'scan-cancel'],
        'firewall-rules' => ['firewall-trial', 'firewall-save', 'firewall-remove'],
        'access-rules' => ['firewall-trial', 'firewall-save', 'firewall-remove'],
        'modsecurity' => ['waf-mode', 'waf-site-mode', 'waf-crs-enable', 'waf-crs-disable'],
        'ssh-configuration' => ['ssh-hardening', 'ssh-port-add', 'ssh-port-remove', 'ssh-config-save'],
        'ssh-keys' => ['key-add', 'key-remove'],
        'ssl-certificates' => ['ssl-renew'],
    ];

    private const SCANNERS = ['malware-scanner', 'rkhunter', 'lynis', 'symlink-scanner'];

    public function overview(): Response
    {
        return response()->view('security-scan-overview', [
            'scanners' => array_intersect_key(self::TITLES, array_flip(self::SCANNERS)),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function scannerStatus(Request $request, string $scanner): JsonResponse
    {
        abort_unless(in_array($scanner, self::SCANNERS, true), 404);
        $result = $this->agent($request, $scanner, ['operation' => 'read', 'account' => null]);
        $status = match (true) {
            ($result['ok'] ?? false) !== true => 'Status unavailable',
            ! empty($result['running']) => 'Running',
            empty($result['available']) => $result['unavailable_reason'] ?? 'Tool unavailable',
            $scanner === 'malware-scanner' && (string) ($result['exit'] ?? '') === '1' => 'Detections reported',
            ($result['result'] ?? null) === 'timeout' => 'Scan timed out',
            ($result['result'] ?? null) === 'success' => 'Completed – review output',
            empty($result['result']) && ! empty($result['output']) => 'Historical output available',
            empty($result['result']) => 'Ready – no recorded scan',
            ($result['state'] ?? null) === 'failed' => 'Scan failed – review output',
            default => 'Review scanner state',
        };

        return response()->json(['status' => $status])->header('Cache-Control', 'no-store, private');
    }

    private const FIREWALL_PAGES = ['firewall-rules', 'modsecurity', 'access-rules'];

    public function firewallOverview(): Response
    {
        return response()->view('firewall-overview', [
            'sections' => array_intersect_key(self::TITLES, array_flip(self::FIREWALL_PAGES)),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function firewallStatus(Request $request, string $section): JsonResponse
    {
        abort_unless(in_array($section, self::FIREWALL_PAGES, true), 404);
        $result = $this->agent($request, $section, ['operation' => 'read']);
        $status = 'Status unavailable';
        $ports = [];
        $access = [];
        if (($result['ok'] ?? false) === true) {
            if ($section === 'modsecurity') {
                $status = ! empty($result['integrated'])
                    ? 'NGINX integration detected · Engine mode: '.($result['mode'] ?? 'Unavailable')
                    : 'No active NGINX ModSecurity configuration detected';
            } elseif (($result['backend'] ?? null) === 'csf') {
                $status = 'CSF active · Manage ports and IP access in CSF Firewall';
            } elseif (is_array($result['zones'] ?? null) && is_array($result['rules'] ?? null)) {
                $saved = count(array_filter($result['rules'], fn (array $rule): bool => ! empty($rule['saved'])));
                $trials = count($result['rules']) - $saved;
                $zones = $result['zones'] ? implode(', ', $result['zones']) : 'None';
                $status = "Active zones: {$zones} · ASDesk rules: {$saved} saved, {$trials} in trial";
                if ($section === 'firewall-rules') {
                    $ports = $this->firewallPorts($result);
                } else {
                    foreach ($result['rules'] as $rule) {
                        if (preg_match('/\bsource address="([^"]+)"/', $rule['rule'] ?? '', $source)) {
                            $access[] = [
                                'source' => $source[1],
                                'zone' => $rule['zone'],
                                'port' => $rule['port'],
                                'protocol' => $rule['protocol'],
                                'state' => ! empty($rule['saved']) ? 'Saved' : (! empty($rule['saving']) ? 'Saving' : 'Trial'),
                            ];
                        }
                    }
                }
            }
        }

        return response()->json(['status' => $status, 'ports' => $ports, 'access' => $access])
            ->header('Cache-Control', 'no-store, private');
    }

    private function firewallPorts(array $result): array
    {
        $ports = [];
        $zone = null;
        foreach (preg_split('/\R/', $result['output'] ?? '') as $line) {
            if ($line !== '' && ! ctype_space($line[0])) {
                $name = explode(' ', trim($line), 2)[0];
                $zone = in_array($name, $result['zones'], true) ? $name : null;
            }
            if ($zone === null || ! preg_match('/^\s+ports:\s*(.*)$/', $line, $match)) {
                continue;
            }
            foreach (preg_split('/\s+/', trim($match[1]), flags: PREG_SPLIT_NO_EMPTY) as $port) {
                if (preg_match('/^(\d+(?:-\d+)?)\/(tcp|udp)$/', $port, $entry)) {
                    $ports[] = ['zone' => $zone, 'port' => $entry[1], 'protocol' => $entry[2], 'state' => 'Zone port'];
                }
            }
        }
        foreach ($result['rules'] as $rule) {
            if (in_array($rule['zone'], $result['zones'], true)) {
                $ports[] = [
                    'zone' => $rule['zone'], 'port' => $rule['port'], 'protocol' => $rule['protocol'],
                    'state' => ! empty($rule['saved']) ? 'Saved rule' : (! empty($rule['saving']) ? 'Saving' : 'Trial rule'),
                ];
            }
        }

        return $ports;
    }

    public function csfOverview(Request $request): Response|JsonResponse
    {
        if ($request->expectsJson() && $request->has('job')) {
            $input = $request->validate(['job' => ['required', 'string', 'regex:/\A[0-9a-f]{32}\z/']]);
            $status = $this->agent($request, 'csf-firewall', ['operation' => 'control-status'] + $input);

            return response()->json($status, ($status['ok'] ?? false) ? 200 : 503)
                ->header('Cache-Control', 'no-store, private');
        }

        $installer = $this->agent($request, 'csf-firewall', ['operation' => 'install-status']);
        if ($request->expectsJson()) {
            return response()->json($installer, ($installer['ok'] ?? false) ? 200 : 503)
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->view('csf-firewall', [
            'csf' => $this->agent($request, 'csf-firewall', ['operation' => 'read']),
            'installer' => $installer,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function csfAction(Request $request): RedirectResponse|Response|JsonResponse
    {
        $input = $request->validate([
            'operation' => ['required', Rule::in([
                'install-csf', 'allow', 'block', 'unblock', 'enable', 'disable', 'restart', 'quick-restart',
                'flush-permanent', 'flush-temporary', 'iptables', 'ip6tables', 'lfd-status',
                'lfd-restart', 'check-updates', 'iptables-test', 'config', 'allow-file',
                'deny-file', 'pre-script', 'post-script', 'add-tcp-ports', 'save-file',
            ])],
            'ip' => ['nullable', 'string', 'max:64'],
            'comment' => ['nullable', 'string', 'max:120'],
            'permanent' => ['sometimes', 'boolean'],
            'confirmation' => ['nullable', 'string', 'max:12'],
            'job' => ['sometimes', 'required', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
            'ssh_port' => ['exclude_unless:operation,install-csf', 'required', 'integer', 'between:1,65535'],
            'file' => ['exclude_unless:operation,save-file', 'required', 'in:config,allow-file,deny-file,pre-script,post-script'],
            'revision' => ['exclude_unless:operation,save-file', 'required', 'regex:/\A[0-9a-f]{64}\z/'],
            'encoded_content' => ['exclude_unless:operation,save-file', 'present', 'nullable', 'string', 'max:349528'],
            'tcp_ports' => ['exclude_unless:operation,add-tcp-ports', 'required', 'string', 'max:256'],
            'panel_port' => ['exclude_unless:operation,install-csf', 'required', 'integer', 'between:1,65535'],
        ]);
        if ($input['operation'] === 'install-csf') {
            $input['ssh_port'] = (int) $input['ssh_port'];
            $input['panel_port'] = (int) $input['panel_port'];
        }
        if ($input['operation'] === 'save-file') {
            abort_unless($request->expectsJson(), 406);
            $input['encoded_content'] ??= '';
        }
        $input['permanent'] = $request->boolean('permanent');
        $input['comment'] = $input['comment'] ?? '';
        $result = $this->agent($request, 'csf-firewall', $input);
        if ($request->expectsJson() && ($input['operation'] === 'install-csf' || isset($input['job']))) {
            $queued = ($result['ok'] ?? false) === true;
            if ($queued) {
                Log::notice('CSF job queued.', [
                    'administrator' => $request->user()->getAuthIdentifier(),
                    'operation' => $input['operation'],
                ]);
            }

            return response()->json([
                'message' => $result['message'] ?? 'CSF installer is unavailable.',
            ], $queued ? 202 : 409)->header('Cache-Control', 'no-store, private');
        }
        if ($request->expectsJson() && in_array($input['operation'], [
            'config', 'allow-file', 'deny-file', 'pre-script', 'post-script', 'add-tcp-ports', 'save-file',
        ], true)) {
            $ok = ($result['ok'] ?? false) === true;
            if ($ok && $input['operation'] === 'add-tcp-ports') {
                Log::notice('CSF inbound and outbound ports saved.', ['administrator' => $request->user()->getAuthIdentifier()]);
            }
            if ($ok && $input['operation'] === 'save-file') {
                Log::notice('CSF file saved.', [
                    'administrator' => $request->user()->getAuthIdentifier(),
                    'file' => $input['file'],
                ]);
            }
            if ($ok && $input['operation'] === 'config') {
                $result['ports'] = $this->agent($request, 'csf-firewall', ['operation' => 'read-port-settings']);
            }

            return response()->json($result, $ok ? 200 : 409)->header('Cache-Control', 'no-store, private');
        }
        if (($result['ok'] ?? false) !== true) {
            return to_route('admin.security.csf-firewall')
                ->withErrors(['csf' => $result['message'] ?? 'CSF request unavailable. Check its state before retrying.'])
                ->withInput($request->only('tcp_ports'));
        }
        Log::notice('CSF command completed.', ['administrator' => $request->user()->getAuthIdentifier(), 'operation' => $input['operation']]);

        if (array_key_exists('output', $result)) {
            return response()->view('csf-firewall', [
                'csf' => $this->agent($request, 'csf-firewall', ['operation' => 'read']),
                'csfOutput' => $result,
            ])->header('Cache-Control', 'no-store, private');
        }

        return to_route('admin.security.csf-firewall')->with('csf_status', $result['message']);
    }

    public function index(Request $request, string $page = 'login-security'): Response
    {
        abort_unless(isset(self::TITLES[$page]), 404);
        if ($page === 'modsecurity') {
            $logs = $request->query('view') === 'logs';

            return response()->view('modsecurity-workspace', [
                'logs' => $logs,
                'result' => $this->agent($request, $page, ['operation' => $logs ? 'waf-logs' : 'read', 'account' => $request->integer('account') ?: null]),
            ])->header('Cache-Control', 'no-store, private');
        }

        $scoped = in_array($page, ['malware-scanner', 'symlink-scanner'], true);
        $accounts = $scoped || $page === 'ssh-keys' ? HostingAccount::query()->whereIn('status', ['active', 'ssl_pending'])
            ->when($page === 'ssh-keys', fn ($query) => $query->where('ssh_enabled', true))
            ->orderBy('username')->get(['id', 'username']) : collect();
        $account = $page === 'ssh-keys' ? $request->integer('account') : null;
        $result = $page === 'login-security'
            ? ['ok' => true, 'other_sessions' => $this->otherSessions($request)?->count()]
            : $this->agent($request, $page, ['operation' => 'read', 'account' => $account]);

        return response()->view('security-center', [
            'page' => $page,
            'title' => self::TITLES[$page],
            'result' => $result,
            'accounts' => $accounts,
            'scoped' => $scoped,
            'selectedAccount' => $account,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, string $page): RedirectResponse
    {
        abort_unless(isset(self::ACTIONS[$page]), 404);
        $scoped = in_array($page, ['malware-scanner', 'symlink-scanner'], true);
        $input = $request->validate([
            'operation' => ['required', Rule::in(self::ACTIONS[$page])],
            'account' => ['exclude_unless:operation,scan-start,key-add,key-remove,waf-site-mode', ($scoped || in_array($page, ['ssh-keys', 'modsecurity'], true)) ? 'required' : 'prohibited', 'integer', 'min:1'],
            'zone' => ['exclude_unless:operation,firewall-trial', 'required', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,31}\z/'],
            'port' => ['exclude_unless:operation,firewall-trial', 'required', 'integer', 'between:1,65535'],
            'protocol' => ['exclude_unless:operation,firewall-trial', 'required', 'in:tcp,udp'],
            'source' => ['exclude_unless:operation,firewall-trial', $page === 'access-rules' ? 'required' : 'prohibited', 'string', 'max:64'],
            'rule_id' => ['exclude_unless:operation,firewall-save,firewall-remove', 'required', 'regex:/\A[0-9a-f]{32}\z/'],
            'mode' => ['exclude_unless:operation,waf-mode,waf-site-mode', 'required', Rule::in($request->input('operation') === 'waf-site-mode' ? ['DetectionOnly', 'On', 'Off', 'Shared'] : ['DetectionOnly', 'On', 'Off'])],
            'tries' => ['exclude_unless:operation,ssh-hardening', 'required', 'integer', 'between:2,10'],
            'grace' => ['exclude_unless:operation,ssh-hardening', 'required', 'integer', 'between:15,120'],
            'ssh_port' => ['exclude_unless:operation,ssh-port-add', 'required', 'integer', 'between:1024,65535'],
            'remove_port' => ['exclude_unless:operation,ssh-port-remove', 'required', 'integer', 'between:1,65535'],
            'port_tested' => ['exclude_unless:operation,ssh-port-remove', 'accepted'],
            'sshd_config' => ['exclude_unless:operation,ssh-config-save', 'required', 'string', 'max:65536'],
            'ssh_config_recovery' => ['exclude_unless:operation,ssh-config-save', 'accepted'],
            'public_key' => ['exclude_unless:operation,key-add', 'required', 'string', 'max:1024'],
            'key_id' => ['exclude_unless:operation,key-remove', 'required', 'regex:/\A[0-9a-f]{32}\z/'],
        ]);
        foreach (['port', 'account', 'tries', 'grace', 'ssh_port', 'remove_port'] as $field) {
            if (isset($input[$field])) {
                $input[$field] = (int) $input[$field];
            }
        }
        if ($input['operation'] === 'ssh-port-remove') {
            $input['port_tested'] = $request->boolean('port_tested');
        }
        if ($input['operation'] === 'ssh-config-save') {
            $input['ssh_config_recovery'] = $request->boolean('ssh_config_recovery');
        }

        if ($page === 'login-security') {
            $query = $this->otherSessions($request);
            abort_if($query === null, 409, 'Database session storage is required.');
            $message = $query->delete().' other administrator sessions revoked.';
        } else {
            $result = $this->agent($request, $page, $input);
            if (($result['ok'] ?? false) !== true) {
                throw ValidationException::withMessages(['security' => $result['message'] ?? 'The security service is unavailable.']);
            }
            $message = $result['message'];
        }

        Log::notice('Security Center action accepted.', [
            'administrator' => $request->user()->getAuthIdentifier(),
            'page' => $page,
            'operation' => $input['operation'],
        ]);

        return to_route('admin.security.'.$page, isset($input['account']) && in_array($page, ['ssh-keys', 'modsecurity'], true) ? ['account' => $input['account']] : [])->with('security_status', $message);
    }

    private function otherSessions(Request $request): ?Builder
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        return DB::connection(config('session.connection'))->table(config('session.table'))
            ->where('user_id', $request->user()->getAuthIdentifier())->where('id', '!=', $request->session()->getId());
    }

    /** @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function agent(Request $request, string $page, array $input): array
    {
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 2);
        if ($socket === false) {
            return [];
        }
        try {
            stream_set_timeout($socket, 25);
            $data = $input + ['action' => 'security_center', 'page' => $page, 'actor' => (int) $request->user()->getAuthIdentifier()];
            $body = json_encode($data, JSON_THROW_ON_ERROR)."\n";
            for ($sent = 0; $sent < strlen($body); $sent += $size) {
                $size = @fwrite($socket, substr($body, $sent));
                if (! $size) {
                    return [];
                }
            }
            $line = @stream_get_line($socket, 1024 * 1024, "\n");
            $result = is_string($line) ? json_decode($line, true) : null;

            return is_array($result) ? $result : [];
        } finally {
            fclose($socket);
        }
    }
}
