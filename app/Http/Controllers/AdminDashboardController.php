<?php

namespace App\Http\Controllers;

use App\WebsitePhpDefault;
use App\Console\WorkerWake;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminDashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $checkedAt = now();
        $since = $checkedAt->copy()->subDay();
        $accountStatuses = DB::table('hosting_accounts')->select('status')->selectRaw('COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status');
        $cards = [
            ['label' => 'Hosting accounts', 'value' => (int) $accountStatuses->sum(), 'route' => 'admin.hosting-accounts.index'],
            ['label' => 'Active accounts', 'value' => (int) $accountStatuses->get('active', 0), 'route' => 'admin.hosting-accounts.index'],
            ['label' => 'Suspended accounts', 'value' => (int) $accountStatuses->get('suspended', 0), 'route' => 'admin.hosting-accounts.index'],
            ['label' => 'Addon domains & subdomains', 'value' => DB::table('hosting_domains')->whereIn('status', ['active', 'ssl_pending', 'suspended'])->count(), 'route' => 'admin.domains.index'],
            ['label' => 'DNS zones', 'value' => DB::table('dns_zones')->where('message', '<>', 'Zone deleted from this server.')->count(), 'route' => 'admin.dns.zones.index'],
            ['label' => 'Managed databases', 'value' => DB::table('sql_databases')->where('present', true)->where('managed', true)->count(), 'route' => 'admin.sql.index'],
            ['label' => 'Managed mailboxes', 'value' => DB::table('mail_resources')->where('kind', 'mailbox')->where('present', true)->where('managed', true)->count(), 'route' => 'admin.email.index'],
            ['label' => 'Successful backups · 24h', 'value' => DB::table('account_operations')->where('action', 'backup')->where('status', 'succeeded')->where('finished_at', '>=', $since)->count(), 'route' => 'admin.account-backups.index'],
        ];
        $backupOperations = DB::table('account_operations')->where('action', 'backup');
        $scheduledBackups = (clone $backupOperations)->whereIn(
            'id',
            DB::table('asdig_scheduled_backup_copies')->select('account_operation_id'),
        );
        $enabledTiers = DB::table('asdig_backup_schedule_tiers')->where('enabled', true);
        $backupStatus = [
            'lastSuccess' => (clone $backupOperations)->where('status', 'succeeded')->max('finished_at'),
            'latestScheduled' => $scheduledBackups->latest('id')->first(['status', 'created_at']),
            'nextRun' => (clone $enabledTiers)->min('next_run_at'),
            'scheduleEnabled' => $enabledTiers->exists(),
        ];
        $queues = [];
        $recent = collect();
        $reviewModules = array_map(static fn (array $entry): string => $entry[0], OperationReviewController::MODULES);
        foreach ([
            ['account_operations', 'Accounts & Backups', 'admin.account-backups.index'],
            ['domain_operations', 'Domains', 'admin.domains.index'],
            ['dns_operations', 'DNS', 'admin.dns.zones.index'],
            ['sql_operations', 'Database', 'admin.sql.index'],
            ['mail_operations', 'Email', 'admin.email.index'],
            ['server_settings_operations', 'Server Settings', 'admin.server-settings.index'],
        ] as [$table, $label, $route]) {
            $module = array_search($table, $reviewModules, true);
            $statuses = DB::table($table)->whereIn('status', ['queued', 'running'])
                ->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
            $openFailures = $module === false ? null : OperationReviewController::failures($table, $module)
                ->whereNull('resolution.operation_id');
            $queues[] = [
                'label' => $label, 'route' => $route,
                'reviewModule' => $module,
                'needsReview' => $openFailures === null ? 0 : (clone $openFailures)->count(),
                'queued' => (int) $statuses->get('queued', 0),
                'running' => (int) $statuses->get('running', 0),
                'failed' => $openFailures === null ? 0 : (clone $openFailures)->where('operation.updated_at', '>=', $since)->count(),
            ];
            $operations = DB::table($table);
            if ($table === 'server_settings_operations') {
                $latestScan = DB::table($table)->where('action', 'services_scan')
                    ->where('status', 'succeeded')->latest('updated_at')->latest('id')->value('id');
                $operations->where(function ($query) use ($latestScan): void {
                    $query->where('action', '<>', 'services_scan')->orWhere('status', '<>', 'succeeded');
                    if ($latestScan !== null) {
                        $query->orWhere('id', $latestScan);
                    }
                });
            }
            $recent = $recent->concat($operations->latest('updated_at')->latest('id')->limit(3)
                ->get(['id', 'action', 'status', 'updated_at'])->map(fn (object $operation): array => [
                    'id' => $operation->id, 'module' => $label, 'route' => $route,
                    'action' => $operation->action, 'status' => $operation->status,
                    'updated_at' => $operation->updated_at,
                ]));
        }
        $server = DB::table('server_settings_states')->find(1);
        $facts = $server ? json_decode($server->facts, true) : [];
        $inventory = $facts['startup_services'] ?? $facts['service_monitor'] ?? null;

        $userActivity = collect();
        if (config('session.driver') === 'database') {
            $sessions = DB::connection(config('session.connection'))
                ->table(config('session.table'))
                ->whereNotNull('user_id')
                ->where('last_activity', '>=', $checkedAt->timestamp - (int) config('session.lifetime') * 60)
                ->orderByDesc('last_activity')
                ->limit(15)
                ->get(['user_id', 'ip_address', 'last_activity']);
            $names = DB::table('users')->whereIn('id', $sessions->pluck('user_id')->unique())->pluck('name', 'id');
            $userActivity = $sessions->filter(fn (object $session): bool => $names->has($session->user_id))
                ->map(function (object $session) use ($names): object {
                    $session->name = $names->get($session->user_id);

                    return $session;
                });
        }

        return response()->view('admin-dashboard', [
            'dashboardDisks' => $facts['disk_usage']['filesystems'] ?? [],
            'dashboardMemory' => $this->memory(),
            'dashboardGiB' => static fn (int $bytes): string => number_format($bytes / 1073741824, 2).' GiB',
            'dashboardCacheOperation' => DB::table('server_settings_operations')
                ->where('action', 'drop_page_cache')->latest('id')->first(['id', 'status', 'message']),
            'userActivity' => $userActivity,
            'systemInformation' => $this->systemInformation($facts ?? [], (int) $request->user()->getAuthIdentifier()),
            'nameservers' => $this->nameservers(),
            'software' => $this->software($facts ?? []),
            'backupStatus' => $backupStatus,
            'checkedAt' => $checkedAt, 'cards' => $cards, 'queues' => $queues,
            'recent' => $recent->sortByDesc('updated_at')->take(3)->values(),
            'accountStatuses' => $accountStatuses,
            'services' => collect($inventory['services'] ?? [])->filter(fn (array $service): bool => ! empty($service['installed']))
                ->sortBy(fn (array $service): int => ($service['state'] ?? '') === 'failed' ? 0 : 1)->values(),
            'serviceCheckedAt' => $inventory['checked_at'] ?? null,
            'serviceError' => $facts['startup_services_error'] ?? null,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function dropCache(Request $request): RedirectResponse
    {
        $request->validate(['drop_cache' => ['required', 'in:yes']]);

        DB::transaction(function () use ($request): void {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (! $state || DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['drop_cache' => 'Server operations are unavailable or busy. Refresh Overview and try again.']);
            }

            DB::table('server_settings_operations')->insert([
                'requested_by' => $request->user()->getAuthIdentifier(),
                'action' => 'drop_page_cache',
                'status' => 'queued',
                'stage' => 'queued',
                'message' => 'Waiting for the server worker.',
                'payload' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');
        });

        return redirect()->route('admin.dashboard');
    }

    private function memory(): array
    {
        $raw = @file_get_contents('/proc/meminfo');
        if ($raw === false) {
            return [];
        }
        preg_match_all('/^([A-Za-z_]+):\s+(\d+) kB$/m', $raw, $matches, PREG_SET_ORDER);
        $values = [];
        foreach ($matches as [, $key, $amount]) {
            $values[$key] = (int) $amount * 1024;
        }
        $total = $values['MemTotal'] ?? 0;
        if ($total === 0 || ! isset($values['MemAvailable'], $values['MemFree'])) {
            return [];
        }
        $swap = $values['SwapTotal'] ?? 0;

        return [
            ['RAM used including cache', max(0, $total - $values['MemFree']), $total],
            ['RAM used excluding reclaimable memory (estimate)', max(0, $total - $values['MemAvailable']), $total],
            ['Swap used', max(0, $swap - ($values['SwapFree'] ?? 0)), $swap],
        ];
    }

    private function systemInformation(array $facts, int $actor): array
    {
        $release = @file_get_contents('/etc/os-release') ?: '';
        $cpu = @file_get_contents('/proc/cpuinfo') ?: '';
        $uptime = @file_get_contents('/proc/uptime');
        preg_match('/^PRETTY_NAME=(.*)$/m', $release, $osName);
        $seconds = is_string($uptime) && preg_match('/^(\d+)/', $uptime, $matches) ? (int) $matches[1] : null;

        $logicalCpus = preg_match_all('/^processor\s*:/m', $cpu);
        $architecture = php_uname('m');

        return [
            'Hostname' => gethostname() ?: null,
            'Primary IPv4' => filter_var($facts['primary_ip'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null,
            'OS' => implode(' · ', array_filter([
                isset($osName[1]) ? trim($osName[1], '"') : PHP_OS_FAMILY,
                $logicalCpus ? $logicalCpus.' logical '.($logicalCpus === 1 ? 'CPU' : 'CPUs') : null,
                $architecture ?: null,
            ])),
            'SSH port' => $this->sshPorts($actor),
            'Uptime' => $seconds === null ? null : sprintf('%d days, %d hours', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600)),
        ];
    }

    private function nameservers(): array
    {
        $operations = DB::table('server_settings_operations')
            ->where('status', 'succeeded')->whereNotNull('result');
        $saved = (clone $operations)->where('action', 'dns_nameserver_setup')->latest('id')->value('result');
        $pair = $saved ? (json_decode($saved, true)['nameserver_pair'] ?? []) : [];
        if ($pair !== []) {
            return $pair;
        }

        $checked = $operations->where('action', 'dns_nameservers')->latest('id')->value('result');
        $entries = $checked ? (json_decode($checked, true)['nameservers'] ?? []) : [];

        return array_map(static fn (array $entry): array => [
            'name' => $entry['name'],
            'ipv4' => $entry['a']['values'][0] ?? null,
            'ipv6' => $entry['aaaa']['values'][0] ?? null,
        ], $entries);
    }

    private function software(array $facts): array
    {
        $database = DB::connection();
        $databaseVersion = in_array($database->getDriverName(), ['mysql', 'mariadb'], true)
            ? $database->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION) : null;

        return [
            'Web server' => $facts['web_server']['version'] ?? null,
            'Default website PHP' => WebsitePhpDefault::version(),
            'Database server' => $databaseVersion ?: null,
        ];
    }

    private function sshPorts(int $actor): ?string
    {
        $socket = @stream_socket_client('unix:///run/asdesk-file-workspace.sock', timeout: 0.5);
        if ($socket === false) {
            return null;
        }

        try {
            stream_set_timeout($socket, 1);
            $payload = json_encode([
                'action' => 'security_center',
                'page' => 'ssh-configuration',
                'operation' => 'read',
                'actor' => $actor,
            ], JSON_THROW_ON_ERROR)."\n";
            if (@fwrite($socket, $payload) !== strlen($payload)) {
                return null;
            }
            $line = @stream_get_line($socket, 65536, "\n");
            $response = is_string($line) ? json_decode($line, true) : null;
            preg_match_all('/^port ([0-9]{1,5})\r?$/mi', $response['output'] ?? '', $matches);
            $ports = array_unique($matches[1]);

            return $ports === [] ? null : implode(', ', $ports);
        } finally {
            fclose($socket);
        }
    }
}
