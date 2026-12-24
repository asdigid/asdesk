<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PhpVersionsController extends Controller
{
    public function index(): View
    {
        return view('php-versions');
    }

    public function status(): JsonResponse
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];

        return response()->json([
            'inventory' => $facts['php_versions'] ?? ['versions' => []],
            'release_inventory' => $facts['php_releases'] ?? null,
            'release_plan' => $facts['php_release_plan'] ?? null,
            'extension_catalog' => config('php-extensions'),
            'extension_controls' => $facts['php_extension_controls'] ?? null,
            'runtime_inventory' => $facts['php'] ?? ['versions' => []],
            'busy' => DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists(),
            'operations' => DB::table('server_settings_operations')->whereIn('action', ['php_version_plan', 'php_install', 'php_scan', 'ioncube_plan', 'ioncube_install', 'php_extensions_scan', 'php_extension_toggle', 'php_extension_batch', 'php_release_scan', 'php_release_plan', 'php_release_apply'])->latest('id')->limit(10)->get(['id', 'action', 'status', 'message', 'created_at']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['php_version_plan', 'php_install'])],
            'extensions' => ['sometimes', 'required', 'array', 'min:1', 'max:15', 'prohibits:extension'],
            'extensions.*' => ['required', 'string', 'distinct', Rule::in(array_keys(config('php-extensions')))],
            'extension' => ['sometimes', 'required', 'prohibits:extensions', Rule::in(array_keys(config('php-extensions')))],
            'version' => ['required', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'plan_id' => ['exclude_unless:action,php_install', 'required', 'integer', 'min:1'],
            'revision' => ['exclude_unless:action,php_install', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'confirmation' => ['exclude_unless:action,php_install', 'required', 'in:INSTALL'],
            'acknowledge' => ['accepted_if:action,php_install'],
        ]);
        if (isset($input['extensions'])) {
            sort($input['extensions']);
        }
        $id = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
            $version = collect($facts['php_versions']['versions'] ?? [])->firstWhere('id', $input['version']);
            if (! $version || (isset($input['extension']) || isset($input['extensions']) ? ! ($version['complete_paths'] ?? false) : ($version['present'] ?? true))) {
                throw ValidationException::withMessages(['version' => 'This runtime is installed, partially present, or not inventoried. Refresh the PHP inventory before installation.']);
            }
            $payload = ['version' => $input['version']];
            if (isset($input['extension'])) {
                $payload['extension'] = $input['extension'];
            }
            if (isset($input['extensions'])) {
                $payload['extensions'] = $input['extensions'];
            }
            if ($input['action'] === 'php_install') {
                $plan = $facts['php_versions']['plan'] ?? [];
                if (($plan['plan_id'] ?? null) !== (int) $input['plan_id'] || ($plan['version'] ?? null) !== $input['version'] || ($plan['revision'] ?? null) !== $input['revision'] || ($plan['extension'] ?? null) !== ($input['extension'] ?? null) || ($plan['extensions'] ?? null) !== ($input['extensions'] ?? null) || ($plan['noop'] ?? false)) {
                    throw ValidationException::withMessages(['revision' => 'Installation plan changed. Review a fresh plan.']);
                }
                $payload += ['plan_id' => (int) $input['plan_id'], 'revision' => $input['revision']];
            }
            $id = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the PHP package worker.', 'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $id;
        });

        return response()->json(['operation_id' => $id], 202)->header('Cache-Control', 'no-store, private');
    }
}
