<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PhpExtensionController extends Controller
{
    private const EXTENSIONS = ['redis', 'soap', 'ldap', 'apcu', 'imagick', 'memcached', 'mongodb', 'xdebug'];

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['php_extensions_scan', 'php_extension_toggle', 'php_extension_batch'])],
            'version' => ['required', Rule::in(['8.2', '8.3', '8.4', '8.5'])],
            'extension' => ['exclude_unless:action,php_extension_toggle', 'required', Rule::in(self::EXTENSIONS)],
            'enabled' => ['exclude_unless:action,php_extension_toggle', 'required', 'boolean'],
            'revision' => ['exclude_unless:action,php_extension_toggle', 'required', 'regex:/\A[a-f0-9]{64}\z/'],
            'confirmation' => ['exclude_unless:action,php_extension_toggle', 'required', Rule::in(['ENABLE', 'DISABLE'])],
            'changes' => ['exclude_unless:action,php_extension_batch', 'required', 'array', 'min:1', 'max:8'],
            'changes.*' => ['required', 'array:extension,enabled,revision'],
            'changes.*.extension' => ['required', 'distinct', Rule::in(self::EXTENSIONS)],
            'changes.*.enabled' => ['required', 'boolean'],
            'changes.*.revision' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            'batch_confirmation' => ['exclude_unless:action,php_extension_batch', 'required', 'in:APPLY'],
            'acknowledge' => ['accepted_if:action,php_extension_toggle', 'accepted_if:action,php_extension_batch'],
        ]);
        if ($input['action'] === 'php_extension_toggle' && $input['confirmation'] !== ((bool) $input['enabled'] ? 'ENABLE' : 'DISABLE')) {
            throw ValidationException::withMessages(['confirmation' => 'Type the action shown in the review.']);
        }
        $identifier = DB::transaction(function () use ($input, $request): int {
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
            if ($input['action'] === 'php_extension_toggle') {
                $inventory = $facts['php_extension_controls'] ?? [];
                $row = collect($inventory['rows'] ?? [])->firstWhere('extension', $input['extension']);
                if (($inventory['version'] ?? null) !== $input['version'] || ! ($row['manageable'] ?? false) || ($row['revision'] ?? null) !== $input['revision'] || ($row['enabled'] ?? null) === (bool) $input['enabled']) {
                    throw ValidationException::withMessages(['revision' => 'Extension state changed or cannot be managed. Refresh controls and review again.']);
                }
                $payload += ['extension' => $input['extension'], 'enabled' => (bool) $input['enabled'], 'revision' => $input['revision']];
            }
            if ($input['action'] === 'php_extension_batch') {
                $inventory = $facts['php_extension_controls'] ?? [];
                $changes = [];
                foreach ($input['changes'] as $change) {
                    $row = collect($inventory['rows'] ?? [])->firstWhere('extension', $change['extension']);
                    if (($inventory['version'] ?? null) !== $input['version'] || ! ($row['manageable'] ?? false) || ($row['revision'] ?? null) !== $change['revision'] || ($row['enabled'] ?? null) === (bool) $change['enabled']) {
                        throw ValidationException::withMessages(['changes' => 'Extension settings changed. Refresh and review the batch again.']);
                    }
                    $changes[] = ['extension' => $change['extension'], 'enabled' => (bool) $change['enabled'], 'revision' => $change['revision']];
                }
                $payload['changes'] = $changes;
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the PHP extension worker.', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        return response()->json(['operation_id' => $identifier], 202)->header('Cache-Control', 'no-store, private');
    }
}
