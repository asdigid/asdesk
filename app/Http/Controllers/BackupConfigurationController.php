<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BackupConfigurationController extends Controller
{
    public function index(): View
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, 512, JSON_THROW_ON_ERROR) : [];

        $schedule = DB::table('asdig_backup_schedule')->find(1);
        $enabledTiers = DB::table('asdig_backup_schedule_tiers')->where('enabled', true)
            ->get(['frequency', 'next_run_at']);

        return view('backup-configuration', [
            'scheduleConfigured' => $schedule?->saved_by !== null || $enabledTiers->isNotEmpty(),
            'enabledSchedules' => $enabledTiers->pluck('frequency')->all(),
            'nextScheduledBackup' => $enabledTiers->pluck('next_run_at')->filter()->min(),
            'settings' => $facts['backup_configuration'] ?? [],
            'configurationError' => $facts['backup_configuration_error'] ?? null,
            'operations' => DB::table('server_settings_operations')->whereIn('action', ['backup_config', 'backup_test'])->latest('id')->limit(10)->get(),
        ]);
    }

    public function status(): JsonResponse
    {
        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, 512, JSON_THROW_ON_ERROR) : [];
        $settings = $facts['backup_configuration'] ?? [];
        $operations = DB::table('server_settings_operations')->whereIn('action', ['backup_config', 'backup_test'])->latest('id')->limit(10)->get(['id', 'action', 'status', 'message', 'created_at']);

        return response()->json([
            'settings' => $settings,
            'configuration_error' => $facts['backup_configuration_error'] ?? null,
            'busy' => DB::table('server_settings_operations')->whereIn('action', ['backup_config', 'backup_test'])->whereIn('status', ['queued', 'running'])->exists(),
            'operations' => $operations,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['backup_config', 'backup_test'])],
            'local_directory' => ['required', 'string', 'max:240', 'regex:~\A/(?:backup|mnt|srv/backups|var/backups/asdesk|var/lib/asdesk-backups)(?:/[a-zA-Z0-9_-]+)*\z~', Rule::notIn(['/mnt', '/srv/backups'])],
            'remote_enabled' => ['required', 'boolean'],
            'remote_host' => ['nullable', 'required_if:remote_enabled,1', 'string', 'max:253', 'regex:/\A[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?\z/'],
            'remote_port' => ['required', 'integer', 'between:1,65535'],
            'remote_user' => ['required', 'string', 'regex:/\A[a-z_][a-z0-9_-]{0,31}\z/'],
            'remote_directory' => ['required', 'string', 'max:240', 'regex:~\A/(?:backup|backups|srv/backups|mnt/backups)/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~'],
            'deleted_account_retention_days' => ['sometimes', 'required', 'integer', 'between:0,3650'],
            'expected_revision' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $identifier = DB::transaction(function () use ($input, $request): int {
            $state = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            $facts = $state ? json_decode($state->facts, true, 512, JSON_THROW_ON_ERROR) : [];
            if (($facts['backup_configuration']['revision'] ?? null) !== $input['expected_revision']) {
                throw ValidationException::withMessages(['expected_revision' => 'Refresh Backup Configuration after the server worker publishes its latest settings.']);
            }
            if (DB::table('server_settings_operations')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another server settings operation is pending. Wait for it to finish.']);
            }
            $payload = collect($input)->except('action')->all();
            $payload['remote_enabled'] = $request->boolean('remote_enabled');
            $payload['remote_port'] = (int) $input['remote_port'];
            $payload['remote_host'] = $input['remote_host'] ?? '';
            if (isset($input['deleted_account_retention_days'])) {
                $payload['deleted_account_retention_days'] = (int) $input['deleted_account_retention_days'];
            }
            $identifier = DB::table('server_settings_operations')->insertGetId([
                'requested_by' => $request->user()->id, 'action' => $input['action'], 'status' => 'queued', 'stage' => 'queued',
                'message' => 'Waiting for the backup destination check.', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return $identifier;
        });

        if ($request->expectsJson()) {
            return response()->json(['operation_id' => $identifier, 'status_url' => route('admin.backup-configuration.status', absolute: false)], 202)->header('Cache-Control', 'no-store, private');
        }

        return redirect()->route('admin.backup-configuration.index')->with('status', 'Request queued. Results update automatically.');
    }
}
