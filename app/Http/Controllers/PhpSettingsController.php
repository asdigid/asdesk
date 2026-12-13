<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PhpSettingsController extends Controller
{
    public function index(Request $request): View
    {
        $input = $request->validate(['section' => ['nullable', Rule::in(['summary', 'information', 'extensions', 'pools', 'configuration'])], 'editor' => ['nullable', Rule::in(['full'])]]);

        if (($input['section'] ?? '') === 'configuration' && ($input['editor'] ?? '') === 'full') {
            return view('php-ini');
        }

        if (($input['section'] ?? '') === 'extensions') {
            return view('php-versions', ['extensionsOnly' => true]);
        }

        return view('php-settings', ['section' => $input['section'] ?? 'summary']);
    }

    public function status(Request $request): JsonResponse
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];

        $inventory = $facts['php'] ?? ['versions' => []];
        foreach ($inventory['versions'] as &$version) {
            $report = $version['information'] ?? [];
            unset($version['information']);
            if ($request->boolean('information')) {
                $decoded = ($report['encoding'] ?? null) === 'zlib-base64' && is_string($report['data'] ?? null) && strlen($report['data']) <= 8000 ? base64_decode($report['data'], true) : false;
                $text = $decoded === false ? false : @gzuncompress($decoded, 262144);
                $version['information'] = $text === false
                    ? ['error' => 'Detailed information is unavailable. Refresh Inventory to collect it.']
                    : ['text' => $text, 'truncated' => (bool) ($report['truncated'] ?? false)];
            }
        }
        unset($version);

        return response()->json([
            'inventory' => $inventory,
            'busy' => DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists(),
            'operations' => DB::table('server_settings_operations')->whereIn('action', ['php_scan', 'php_config', 'php_ini_read', 'php_ini_write', 'ioncube_plan', 'ioncube_install'])->latest('id')->limit(10)->get(['id', 'action', 'status', 'stage', 'message', 'created_at']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['php_scan', 'php_config'])],
            'version' => ['exclude_unless:action,php_config', 'required', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'revision' => ['exclude_unless:action,php_config', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'acknowledge' => ['accepted_if:action,php_config'],
            'settings' => ['exclude_unless:action,php_config', 'required', 'array:memory_limit,upload_max_filesize,post_max_size,max_execution_time,max_input_time,max_input_vars,display_errors,log_errors,expose_php'],
            'settings.memory_limit' => ['exclude_unless:action,php_config', 'required', 'string', 'regex:/\A[1-9][0-9]{0,3}M\z/'],
            'settings.upload_max_filesize' => ['exclude_unless:action,php_config', 'required', 'string', 'regex:/\A[1-9][0-9]{0,3}M\z/'],
            'settings.post_max_size' => ['exclude_unless:action,php_config', 'required', 'string', 'regex:/\A[1-9][0-9]{0,3}M\z/'],
            'settings.max_execution_time' => ['exclude_unless:action,php_config', 'required', 'integer', 'between:30,900'],
            'settings.max_input_time' => ['exclude_unless:action,php_config', 'required', 'integer', 'between:30,900'],
            'settings.max_input_vars' => ['exclude_unless:action,php_config', 'required', 'integer', 'between:1000,20000'],
            'settings.display_errors' => ['exclude_unless:action,php_config', 'required', Rule::in(['On', 'Off'])],
            'settings.log_errors' => ['exclude_unless:action,php_config', 'required', Rule::in(['On', 'Off'])],
            'settings.expose_php' => ['exclude_unless:action,php_config', 'required', Rule::in(['On', 'Off'])],
        ]);
        if ($input['action'] === 'php_config') {
            $sizes = ['memory_limit' => [64, 2048], 'upload_max_filesize' => [1, 1024], 'post_max_size' => [1, 2048]];
            foreach ($sizes as $field => [$minimum, $maximum]) {
                $value = (int) $input['settings'][$field];
                if ($value < $minimum || $value > $maximum) {
                    throw ValidationException::withMessages(['settings.'.$field => "Choose a value from {$minimum}M to {$maximum}M."]);
                }
            }
            if ((int) $input['settings']['post_max_size'] < (int) $input['settings']['upload_max_filesize'] || (int) $input['settings']['memory_limit'] < (int) $input['settings']['post_max_size']) {
                throw ValidationException::withMessages(['settings.post_max_size' => 'Memory limit must cover post size, and post size must cover upload size.']);
            }
        }
        $identifier = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server operation is pending. Wait for it to finish.']);
            }
            $payload = [];
            if ($input['action'] === 'php_config') {
                $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
                $version = collect($facts['php']['versions'] ?? [])->firstWhere('id', $input['version']);
                if (! ($version['installed'] ?? false) || ! ($version['active'] ?? false) || ($version['revision'] ?? null) !== $input['revision']) {
                    throw ValidationException::withMessages(['revision' => 'PHP changed or the runtime is unavailable. Refresh the inventory before applying.']);
                }
                $payload = ['version' => $input['version'], 'revision' => $input['revision'], 'settings' => array_map('strval', $input['settings'])];
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the PHP settings worker.', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        return response()->json(['operation_id' => $identifier], 202)->header('Cache-Control', 'no-store, private');
    }
}
