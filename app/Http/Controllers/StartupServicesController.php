<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Support\DashboardReadings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StartupServicesController extends Controller
{
    public function index(): View
    {
        return view('service-monitor', ['startup' => true]);
    }

    public function status(): JsonResponse
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
        $inventory = $facts['startup_services'] ?? $facts['service_monitor'] ?? null;
        if (request()->boolean('dashboard') && $inventory) {
            $services = array_values(array_filter($inventory['services'] ?? [], static fn (array $service): bool => $service['installed'] ?? false));
            $live = app(DashboardReadings::class)->serviceStates($services);
            if ($live !== null) {
                foreach ($services as &$service) {
                    $current = $live[$service['id']] ?? null;
                    if (! $current) {
                        continue;
                    }
                    $substate = $current['SubState'] ?? 'unknown';
                    if ($service['state'] !== $current['ActiveState'] || ($service['substate'] ?? null) !== $substate
                        || (int) ($service['pid'] ?? 0) !== (int) ($current['MainPID'] ?? 0)) {
                        $service['runtime_actions'] = [];
                        $service['runtime_revision'] = null;
                    }
                    $service['state'] = $current['ActiveState'];
                    $service['substate'] = $substate;
                    $service['startup'] = ($current['UnitFileState'] ?? '') ?: $service['startup'];
                    $service['pid'] = (int) ($current['MainPID'] ?? 0) ?: null;
                    $service['active_since'] = ($current['ActiveEnterTimestamp'] ?? '') ?: null;
                }
                unset($service);
                $inventory = ['services' => $services, 'checked_at' => now()->toIso8601String()];
            }
        }

        return response()->json([
            'inventory' => $inventory,
            'inventory_error' => $facts['startup_services_error'] ?? null,
            'busy' => DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists(),
            'operations' => DB::table('server_settings_operations')->whereIn('action', ['startup_scan', 'service_startup', 'services_scan', 'service_runtime'])->latest('id')->limit(10)->get(['id', 'status', 'message', 'created_at']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['startup_scan', 'service_startup', 'services_scan', 'service_runtime'])],
            'service' => ['exclude_if:action,startup_scan,services_scan', 'required', 'string', 'max:80'],
            'enabled' => ['exclude_unless:action,service_startup', 'required', 'boolean'],
            'revision' => ['exclude_if:action,startup_scan,services_scan', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'operation' => ['exclude_unless:action,service_runtime', 'required', Rule::in(['start', 'stop', 'restart', 'reload'])],
            'confirmation' => ['exclude_unless:action,service_runtime', 'required', Rule::in(['START', 'STOP', 'RESTART', 'RELOAD'])],
            'acknowledge' => ['accepted_if:action,service_startup', 'accepted_if:action,service_runtime'],
        ]);
        $identifier = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $payload = [];
            if ($input['action'] === 'service_startup') {
                $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
                $service = collect($facts['startup_services']['services'] ?? [])->firstWhere('id', $input['service']);
                $permission = $request->boolean('enabled') ? 'can_enable' : 'can_disable';
                if (! ($service[$permission] ?? false) || ($service['revision'] ?? null) !== $input['revision']) {
                    throw ValidationException::withMessages(['service' => 'Startup settings changed or this action is protected. Refresh before applying.']);
                }
                $payload = ['service' => $input['service'], 'enabled' => $request->boolean('enabled'), 'revision' => $input['revision']];
            }
            if ($input['action'] === 'service_runtime') {
                $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
                $service = collect($facts['startup_services']['services'] ?? [])->firstWhere('id', $input['service']);
                if (! in_array($input['operation'], $service['runtime_actions'] ?? [], true) || ($service['runtime_revision'] ?? null) !== $input['revision'] || $input['confirmation'] !== strtoupper($input['operation'])) {
                    throw ValidationException::withMessages(['service' => 'Service state changed or this action is protected. Refresh and review again.']);
                }
                $payload = ['service' => $input['service'], 'operation' => $input['operation'], 'revision' => $input['revision']];
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the service manager worker.', 'payload' => json_encode($payload, JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        return response()->json(['operation_id' => $identifier], 202)->header('Cache-Control', 'no-store, private');
    }
}
