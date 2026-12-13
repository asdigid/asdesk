<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IoncubeController extends Controller
{
    public function result(int $operation): JsonResponse
    {
        $row = DB::table('server_settings_operations')->where('action', 'ioncube_plan')->where('status', 'succeeded')->find($operation);
        abort_unless($row, 404);
        $result = json_decode($row->result ?? '{}', true);

        return response()->json(['plan' => $result['plan'] ?? null])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['ioncube_plan', 'ioncube_install'])],
            'version' => ['required', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'plan_id' => ['exclude_unless:action,ioncube_install', 'required', 'integer', 'min:1'],
            'revision' => ['exclude_unless:action,ioncube_install', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'confirmation' => ['exclude_unless:action,ioncube_install', 'required', 'in:INSTALL'],
            'acknowledge' => ['accepted_if:action,ioncube_install'],
            'license' => ['accepted_if:action,ioncube_install'],
        ]);
        $id = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
            $runtime = collect($facts['php']['versions'] ?? [])->firstWhere('id', $input['version']);
            if (! ($runtime['installed'] ?? false) || ! ($runtime['active'] ?? false) || isset($runtime['error'])) {
                throw ValidationException::withMessages(['version' => 'Refresh PHP inventory and select an active, healthy runtime.']);
            }
            $payload = ['version' => $input['version']];
            if ($input['action'] === 'ioncube_install') {
                $plan = $facts['ioncube']['plan'] ?? [];
                if (($plan['plan_id'] ?? null) !== (int) $input['plan_id'] || ($plan['version'] ?? null) !== $input['version'] || ($plan['revision'] ?? null) !== $input['revision'] || ($plan['noop'] ?? false)) {
                    throw ValidationException::withMessages(['revision' => 'ionCube review changed. Request a fresh review.']);
                }
                $payload += ['plan_id' => (int) $input['plan_id'], 'revision' => $input['revision']];
            }
            $id = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the ionCube worker.', 'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $id;
        });

        return response()->json(['operation_id' => $id], 202)->header('Cache-Control', 'no-store, private');
    }
}
