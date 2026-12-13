<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LiveInventoryController extends Controller
{
    public const TOOL_REPORTS = ['monit_summary', 'screen_list', 'shell_uptime', 'shell_disk', 'shell_memory', 'shell_failed_units', 'shell_vmstat', 'shell_memory_mib', 'shell_interfaces', 'shell_ports'];

    private const REPORTS = ['sar_today', 'sar_yesterday', 'netdata_read', ...self::TOOL_REPORTS];

    private const ACTIONS = [
        'web' => 'web_inventory_read',
        'website' => 'web_site_read',
        'php' => 'php_scan',
        'php-cli' => 'php_runtime_scan',
        'php-tools' => 'ffmpeg_scan',
        'sar-today' => 'sar_today',
        'sar-yesterday' => 'sar_yesterday',
        'netdata' => 'netdata_read',
        'monitoring' => 'live_monitor_scan',
        'services' => 'services_scan',
        'storage' => 'disk_scan',
        'clock' => 'time_scan',
        'monit-summary' => 'monit_summary',
        'screen-list' => 'screen_list',
        'shell-uptime' => 'shell_uptime',
        'shell-disk' => 'shell_disk',
        'shell-memory' => 'shell_memory',
        'shell-failed-units' => 'shell_failed_units',
        'shell-vmstat' => 'shell_vmstat',
        'shell-memory-mib' => 'shell_memory_mib',
        'shell-interfaces' => 'shell_interfaces',
        'shell-ports' => 'shell_ports',
    ];

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'module' => ['required', Rule::in(array_keys(self::ACTIONS))],
            'command' => ['prohibited'],
            'site' => ['required_if:module,website', 'prohibited_unless:module,website', 'string', 'max:255',
                'regex:/\A(?:(?:(?:asdig|asdesk)-account-)?[a-z][a-z0-9_]{2,15}|(?:asdig|asdesk)-domain-[1-9][0-9]{0,17}|(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9]{0,61}[a-z0-9])\.conf\z/'],
        ]);
        $action = self::ACTIONS[$input['module']];
        $actor = $request->user()->id;
        $id = DB::transaction(function () use ($input, $action, $actor): ?int {
            DB::table('server_settings_states')->insertOrIgnore([
                'id' => 1, 'facts' => '{}', 'checked_at' => now()->subMinutes(5),
            ]);
            DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (! isset($input['site']) && ! in_array($action, self::REPORTS, true)) {
                $recent = DB::table('server_settings_operations')
                    ->when($action !== 'live_monitor_scan', fn ($query) => $query->where('requested_by', $actor))
                    ->where('action', $action)
                    ->where('status', 'succeeded')->where('finished_at', '>=', now()->subSeconds(20))
                    ->latest('id')->value('id');
                if ($recent !== null) {
                    return (int) $recent;
                }
            }
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                return null;
            }
            $id = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $actor, 'action' => $action, 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting to read current server data.',
                'payload' => json_encode(isset($input['site']) ? ['site' => $input['site']] : (object) [], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $id;
        });

        return response()->json(['operation_id' => $id], $id === null ? 409 : 202)
            ->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, int $operation): JsonResponse
    {
        $row = DB::table('server_settings_operations')->where('id', $operation)
            ->where(fn ($query) => $query->where('requested_by', $request->user()->id)
                ->orWhere(fn ($shared) => $shared->where('action', 'live_monitor_scan')->where('status', 'succeeded')
                    ->where('finished_at', '>=', now()->subMinutes(2))))
            ->whereIn('action', self::ACTIONS)
            ->first(['action', 'status', 'message', 'result', 'finished_at']);
        abort_if($row === null, 404);

        $reportAction = in_array($row->action, self::REPORTS, true);
        abort_if($reportAction && $row->finished_at !== null && $row->finished_at < now()->subMinutes(15)->toDateTimeString(), 404);

        return response()->json([
            'report' => $reportAction && $row->status === 'succeeded' && $row->result
                ? (json_decode($row->result, true, flags: JSON_THROW_ON_ERROR)['monitoring_report'] ?? null)
                : null,
            'status' => $row->status,
            'message' => $row->message,
            'site' => $row->action === 'web_site_read' && $row->status === 'succeeded' && $row->result
                ? (json_decode($row->result, true, flags: JSON_THROW_ON_ERROR)['site'] ?? null)
                : null,
        ])->header('Cache-Control', 'no-store, private');
    }
}
